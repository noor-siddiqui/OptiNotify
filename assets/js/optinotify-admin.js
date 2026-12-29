/**
 * OptiNotify Admin UI behaviors: snippet parser, media picker, topics editor,
 * cold prompt warning toggle, live notification previews, and test send.
 *
 * @package OptiNotify
 */

( function () {
	'use strict';

	const cfg = window.optiNotifyAdmin || {};
	const i18n = cfg.i18n || {};

	/**
	 * Parse a Firebase Web Config snippet (JSON or JS object literal).
	 *
	 * @param {string} raw
	 * @return {Object<string, string>}
	 */
	function parseFirebaseSnippet( raw ) {
		const text = ( raw || '' ).trim();
		const keys = [ 'apiKey', 'projectId', 'messagingSenderId', 'appId' ];
		const out = {};

		if ( ! text ) {
			return out;
		}

		try {
			const parsed = JSON.parse( text );
			if ( parsed && typeof parsed === 'object' ) {
				keys.forEach( ( key ) => {
					if ( typeof parsed[ key ] === 'string' && parsed[ key ].trim() ) {
						out[ key ] = parsed[ key ].trim();
					}
				} );
				return out;
			}
		} catch ( e ) {
			// Fall back to JS object literal regex extraction.
		}

		const cleaned = text
			.replace( /\/\*[\s\S]*?\*\//g, '' )
			.replace( /^\s*\/\/.*$/gm, '' );

		keys.forEach( ( key ) => {
			const re = new RegExp(
				'(?:["\']?' + key + '["\']?)\\s*:\\s*(?:"([^"]*)"|\'([^\']*)\')'
			);
			const match = cleaned.match( re );
			if ( match ) {
				const value = ( match[ 1 ] || match[ 2 ] || '' ).trim();
				if ( value ) {
					out[ key ] = value;
				}
			}
		} );

		return out;
	}

	/**
	 * Compute live UTM-tagged URL preview matching PHP Composer::build_target_url_with_utm().
	 *
	 * @param {string} rawUrl
	 * @param {string} rawCampaign
	 * @return {string}
	 */
	function computeUtmUrl( rawUrl, rawCampaign ) {
		const url = ( rawUrl || '' ).trim();
		if ( ! /^https?:\/\//i.test( url ) ) {
			return '';
		}

		let base = url;
		let fragment = '';
		const hashIdx = url.indexOf( '#' );
		if ( hashIdx !== -1 ) {
			base = url.slice( 0, hashIdx );
			fragment = url.slice( hashIdx );
		}

		const slug = ( rawCampaign || '' )
			.toLowerCase()
			.trim()
			.replace( /\s+/g, '-' )
			.replace( /[^a-z0-9_-]/g, '' )
			.replace( /-+/g, '-' )
			.replace( /^[-_]+|[-_]+$/g, '' );

		try {
			const u = new URL( base );
			u.searchParams.set( 'utm_source', 'optinotify' );
			u.searchParams.set( 'utm_medium', 'webpush' );
			if ( slug ) {
				u.searchParams.set( 'utm_campaign', slug );
			} else {
				u.searchParams.delete( 'utm_campaign' );
			}
			return u.toString() + fragment;
		} catch ( e ) {
			return url;
		}
	}

	/**
	 * Wire Firebase snippet auto-parser.
	 */
	function initSnippetParser() {
		const btn = document.getElementById( 'optinotify-parse-snippet' );
		const textarea = document.getElementById( 'optinotify-firebase-snippet' );
		const status = document.getElementById( 'optinotify-parse-status' );
		if ( ! btn || ! textarea ) {
			return;
		}

		btn.addEventListener( 'click', () => {
			const extracted = parseFirebaseSnippet( textarea.value );
			const found = Object.keys( extracted );
			if ( ! found.length ) {
				if ( status ) {
					status.textContent = i18n.parsedEmpty || 'No Firebase fields found.';
					status.className = 'optinotify-inline-status is-error';
				}
				return;
			}

			found.forEach( ( key ) => {
				const input = document.querySelector( '[data-firebase-field="' + key + '"]' );
				if ( input ) {
					input.value = extracted[ key ];
				}
			} );

			if ( status ) {
				status.textContent = i18n.parsedOk || 'Firebase fields populated.';
				status.className = 'optinotify-inline-status is-success';
			}
		} );
	}

	/**
	 * Toggle Cold Prompt warning badge dynamically.
	 */
	function initColdWarning() {
		const select = document.getElementById( 'optinotify-optin-mode' );
		const warning = document.getElementById( 'optinotify-cold-warning' );
		if ( ! select || ! warning ) {
			return;
		}

		const sync = () => {
			if ( select.value === 'cold' ) {
				warning.removeAttribute( 'hidden' );
			} else {
				warning.setAttribute( 'hidden', 'hidden' );
			}
		};

		select.addEventListener( 'change', sync );
		sync();
	}

	/**
	 * Wire WordPress Media Library pickers.
	 */
	function initMediaPickers() {
		document.addEventListener( 'click', ( event ) => {
			const btn = event.target.closest( '.optinotify-media-btn' );
			if ( ! btn || ! window.wp || ! window.wp.media ) {
				return;
			}

			event.preventDefault();
			const selector = btn.getAttribute( 'data-target' );
			const targetInput = selector ? document.querySelector( selector ) : null;
			if ( ! targetInput ) {
				return;
			}

			const frame = window.wp.media( {
				title: i18n.selectImage || 'Select Image',
				button: { text: i18n.useImage || 'Use This Image' },
				multiple: false,
				library: { type: 'image' },
			} );

			frame.on( 'select', () => {
				const attachment = frame.state().get( 'selection' ).first();
				if ( attachment ) {
					const json = attachment.toJSON();
					targetInput.value = json.url || '';
					targetInput.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				}
			} );

			frame.open();
		} );
	}

	/**
	 * Wire dynamic Topics editor rows.
	 */
	function initTopicsEditor() {
		const addBtn = document.getElementById( 'optinotify-add-topic' );
		const tbody = document.getElementById( 'optinotify-topics-rows' );
		if ( ! addBtn || ! tbody ) {
			return;
		}

		let nextIndex = parseInt( addBtn.getAttribute( 'data-next-index' ) || '0', 10 );

		addBtn.addEventListener( 'click', () => {
			const tr = document.createElement( 'tr' );

			const tdSlug = document.createElement( 'td' );
			const slugInput = document.createElement( 'input' );
			slugInput.type = 'text';
			slugInput.name = 'optinotify_settings[topics][' + nextIndex + '][slug]';
			slugInput.className = 'regular-text code';
			slugInput.placeholder = i18n.slugPlaceholder || 'topic_slug';
			tdSlug.appendChild( slugInput );

			const tdLabel = document.createElement( 'td' );
			const labelInput = document.createElement( 'input' );
			labelInput.type = 'text';
			labelInput.name = 'optinotify_settings[topics][' + nextIndex + '][label]';
			labelInput.className = 'regular-text';
			labelInput.placeholder = i18n.labelPlaceholder || 'Topic Label';
			tdLabel.appendChild( labelInput );

			const tdAction = document.createElement( 'td' );
			const removeBtn = document.createElement( 'button' );
			removeBtn.type = 'button';
			removeBtn.className = 'button button-link-delete optinotify-remove-topic';
			removeBtn.textContent = i18n.removeLabel || 'Remove';
			tdAction.appendChild( removeBtn );

			tr.appendChild( tdSlug );
			tr.appendChild( tdLabel );
			tr.appendChild( tdAction );
			tbody.appendChild( tr );

			nextIndex += 1;
		} );

		tbody.addEventListener( 'click', ( event ) => {
			const removeBtn = event.target.closest( '.optinotify-remove-topic' );
			if ( ! removeBtn ) {
				return;
			}
			const row = removeBtn.closest( 'tr' );
			if ( row ) {
				row.remove();
			}
		} );
	}

	/**
	 * Wire Campaign Composer live previews and UTM preview.
	 */
	function initComposerPreviews() {
		const titleInput = document.getElementById( 'optinotify-title' );
		const bodyInput = document.getElementById( 'optinotify-body' );
		const imageInput = document.getElementById( 'optinotify-image-url' );
		const clearImageBtn = document.getElementById( 'optinotify-clear-image' );
		const targetUrlInput = document.getElementById( 'optinotify-target-url' );
		const utmInput = document.getElementById( 'optinotify-utm-campaign' );
		const utmPreview = document.getElementById( 'optinotify-utm-preview' );

		if ( ! titleInput && ! bodyInput && ! imageInput ) {
			return;
		}

		const updateText = ( selector, value, fallback ) => {
			document.querySelectorAll( selector ).forEach( ( el ) => {
				el.textContent = value && value.trim() ? value : fallback;
			} );
		};

		const updateHero = ( value ) => {
			const url = ( value || '' ).trim();
			const valid = /^https?:\/\//i.test( url );
			document.querySelectorAll( '[data-preview="hero"]' ).forEach( ( img ) => {
				const wrapper = img.closest( '.optinotify-preview-hero' );
				if ( valid ) {
					img.setAttribute( 'src', url );
					if ( wrapper ) {
						wrapper.removeAttribute( 'hidden' );
					}
				} else {
					img.setAttribute( 'src', '' );
					if ( wrapper ) {
						wrapper.setAttribute( 'hidden', 'hidden' );
					}
				}
			} );
		};

		const updateUtm = () => {
			if ( utmPreview && targetUrlInput ) {
				utmPreview.textContent = computeUtmUrl(
					targetUrlInput.value,
					utmInput ? utmInput.value : ''
				);
			}
		};

		if ( titleInput ) {
			titleInput.addEventListener( 'input', () => {
				updateText( '[data-preview="title"]', titleInput.value, 'Notification Title' );
			} );
		}

		if ( bodyInput ) {
			bodyInput.addEventListener( 'input', () => {
				updateText(
					'[data-preview="body"]',
					bodyInput.value,
					'Your notification message preview appears here.'
				);
			} );
		}

		if ( imageInput ) {
			imageInput.addEventListener( 'input', () => updateHero( imageInput.value ) );
		}

		if ( clearImageBtn && imageInput ) {
			clearImageBtn.addEventListener( 'click', () => {
				imageInput.value = '';
				updateHero( '' );
			} );
		}

		if ( targetUrlInput ) {
			targetUrlInput.addEventListener( 'input', updateUtm );
		}
		if ( utmInput ) {
			utmInput.addEventListener( 'input', updateUtm );
		}
	}

	/**
	 * Wire "Send Test" button calling POST /wp-json/optinotify/v1/test.
	 */
	function initTestSend() {
		const btn = document.getElementById( 'optinotify-send-test' );
		const useTokenBtn = document.getElementById( 'optinotify-use-browser-token' );
		const tokenInput = document.getElementById( 'optinotify-test-token' );
		const status = document.getElementById( 'optinotify-test-status' );
		const titleInput = document.getElementById( 'optinotify-title' );
		const bodyInput = document.getElementById( 'optinotify-body' );
		const urlInput = document.getElementById( 'optinotify-target-url' );

		if ( ! btn || ! tokenInput ) {
			return;
		}

		if ( useTokenBtn ) {
			useTokenBtn.addEventListener( 'click', () => {
				let storedToken = '';
				try {
					storedToken = ( window.localStorage.getItem( 'optinotify_token' ) || '' ).trim();
				} catch ( e ) {
					storedToken = '';
				}

				if ( storedToken ) {
					tokenInput.value = storedToken;
					if ( status ) {
						status.textContent = i18n.tokenFilled || 'Browser FCM token loaded from this device.';
						status.className = 'optinotify-inline-status is-success';
					}
					return;
				}

				const endpoint = ( cfg.restUrl || '/wp-json/optinotify/v1/' ) + 'my-token';
				useTokenBtn.disabled = true;
				if ( status ) {
					status.textContent =
						i18n.tokenChecking || 'Checking for your subscribed device token…';
					status.className = 'optinotify-inline-status';
				}

				fetch( endpoint, {
					method: 'GET',
					credentials: 'same-origin',
					headers: {
						Accept: 'application/json',
						'X-WP-Nonce': cfg.nonce || '',
					},
				} )
					.then( ( res ) =>
						res.ok ? res.json() : null
					)
					.then( ( data ) => {
						const accountToken =
							data && typeof data.token === 'string' ? data.token.trim() : '';
						if ( accountToken ) {
							tokenInput.value = accountToken;
							if ( status ) {
								status.textContent =
									i18n.tokenFilledAccount ||
									'Loaded FCM token from your subscribed admin account.';
								status.className = 'optinotify-inline-status is-success';
							}
						} else if ( status ) {
							status.textContent =
								i18n.tokenMissing ||
								'No FCM token found in this browser or your admin account yet. Subscribe on your site frontend first — if you already clicked Allow, open DevTools Console to check for [OptiNotify] errors or run OptiNotify → Diagnostics.';
							status.className = 'optinotify-inline-status is-error';
						}
					} )
					.catch( () => {
						if ( status ) {
							status.textContent =
								i18n.tokenMissing ||
								'No FCM token found in this browser or your admin account yet. Subscribe on your site frontend first — if you already clicked Allow, open DevTools Console to check for [OptiNotify] errors or run OptiNotify → Diagnostics.';
							status.className = 'optinotify-inline-status is-error';
						}
					} )
					.finally( () => {
						useTokenBtn.disabled = false;
					} );
			} );
		}

		btn.addEventListener( 'click', () => {
			const token = tokenInput.value.trim();
			const title = titleInput ? titleInput.value.trim() : '';
			const body = bodyInput ? bodyInput.value.trim() : '';
			const url = urlInput ? urlInput.value.trim() : '';

			if ( ! token || ! title || !body ) {
				if ( status ) {
					status.textContent = i18n.testMissingInput || 'Enter token, title, and body.';
					status.className = 'optinotify-inline-status is-error';
				}
				return;
			}

			btn.disabled = true;
			if ( status ) {
				status.textContent = i18n.testSending || 'Sending test notification…';
				status.className = 'optinotify-inline-status';
			}

			const endpoint = ( cfg.restUrl || '/wp-json/optinotify/v1/' ) + 'test';

			fetch( endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': cfg.nonce || '',
				},
				body: JSON.stringify( { token, title, body, url } ),
			} )
				.then( ( res ) =>
					res.json().then( ( data ) => ( { ok: res.ok, data } ) )
				)
				.then( ( result ) => {
					if ( result.ok && result.data && result.data.success ) {
						if ( status ) {
							status.textContent = i18n.testSent || 'Test notification sent.';
							status.className = 'optinotify-inline-status is-success';
						}
					} else {
						const code =
							( result.data && ( result.data.error_code || result.data.message ) ) ||
							'';
						if ( status ) {
							status.textContent =
								( i18n.testError || 'Failed to send test notification.' ) +
								( code ? ' (' + code + ')' : '' );
							status.className = 'optinotify-inline-status is-error';
						}
					}
				} )
				.catch( () => {
					if ( status ) {
						status.textContent = i18n.testError || 'Failed to send test notification.';
						status.className = 'optinotify-inline-status is-error';
					}
				} )
				.finally( () => {
					btn.disabled = false;
				} );
		} );
	}

	/**
	 * Confirm before cancelling campaigns.
	 */
	function initCancelConfirm() {
		document.addEventListener( 'click', ( event ) => {
			const el = event.target.closest( '.optinotify-confirm-cancel' );
			if ( ! el ) {
				return;
			}
			const msg = i18n.confirmCancel || 'Are you sure you want to cancel this campaign?';
			if ( ! window.confirm( msg ) ) {
				event.preventDefault();
			}
		} );
	}

	function boot() {
		initSnippetParser();
		initColdWarning();
		initMediaPickers();
		initTopicsEditor();
		initComposerPreviews();
		initTestSend();
		initCancelConfirm();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
