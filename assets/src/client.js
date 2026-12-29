import { initializeApp } from 'firebase/app';
import { getMessaging, getToken, deleteToken, isSupported } from 'firebase/messaging';

( function () {
	'use strict';

	const config = window.optiNotifyConfig;
	if ( ! config || typeof config !== 'object' ) {
		return;
	}

	const STORAGE_KEYS = {
		token: 'optinotify_token',
		topics: 'optinotify_topics',
		dismissedAt: 'optinotify_dismissed_at',
		pageviews: 'optinotify_pageviews',
		iosDismissedAt: 'optinotify_ios_guide_dismissed_at',
	};

	const toBool = ( val ) => val === true || val === '1' || val === 1 || val === 'true';
	const toInt = ( val, fallback ) => {
		const n = Number.parseInt( val, 10 );
		return Number.isFinite( n ) ? n : fallback;
	};

	const firebaseCfg = config.firebase || {};
	const rest = config.rest || {};
	const i18n = config.i18n || {};
	const topicEntries =
		config.topics && typeof config.topics === 'object' ? Object.entries( config.topics ) : [];
	const allTopicSlugs = topicEntries.map( ( [ slug ] ) => slug );

	const optinMode = String( config.optinMode || 'slide_in' );
	const slideInDelay = Math.max( 0, toInt( config.slideInDelay, 5 ) );
	const slideInScroll = Math.max( 0, Math.min( 100, toInt( config.slideInScroll, 30 ) ) );
	const slideInPageviews = Math.max( 1, toInt( config.slideInPageviews, 1 ) );
	const dismissCooldownMs = Math.max( 1, toInt( config.dismissCooldownDays, 7 ) ) * 86400 * 1000;
	const iosPwaGuideEnabled = toBool( config.iosPwaGuide );

	let currentNonce = String( config.nonce || '' );
	let messagingInstance = null;
	let swRegistrationPromise = null;
	let recentCache = null;
	let promptShown = false;

	const storage = {
		get( key ) {
			try {
				return window.localStorage.getItem( key );
			} catch ( err ) {
				return null;
			}
		},
		set( key, value ) {
			try {
				window.localStorage.setItem( key, String( value ) );
			} catch ( err ) {
				// Ignore storage errors in private browsing.
			}
		},
		remove( key ) {
			try {
				window.localStorage.removeItem( key );
			} catch ( err ) {
				// Ignore storage errors.
			}
		},
	};

	function hasValidFirebaseConfig() {
		return Boolean(
			firebaseCfg.apiKey &&
				firebaseCfg.projectId &&
				firebaseCfg.messagingSenderId &&
				firebaseCfg.appId &&
				config.vapidKey
		);
	}

	function detectPlatform() {
		const ua = navigator.userAgent || '';
		if (
			/iPhone|iPad|iPod/i.test( ua ) ||
			( /Macintosh/i.test( ua ) && navigator.maxTouchPoints > 1 )
		) {
			return 'ios';
		}
		if ( /Android/i.test( ua ) ) {
			return 'android';
		}
		return 'desktop';
	}

	function detectBrowser() {
		const ua = navigator.userAgent || '';
		if ( navigator.brave && typeof navigator.brave.isBrave === 'function' ) {
			return 'brave';
		}
		if ( /Edg|EdgiOS|EdgA/i.test( ua ) ) {
			return 'edge';
		}
		if ( /Firefox|FxiOS/i.test( ua ) ) {
			return 'firefox';
		}
		if ( /Chrome|CriOS/i.test( ua ) ) {
			return 'chrome';
		}
		if ( /Safari/i.test( ua ) ) {
			return 'safari';
		}
		return 'unknown';
	}

	function isIosSafariNonStandalone() {
		const ua = navigator.userAgent || '';
		const isIos =
			/iPhone|iPad|iPod/i.test( ua ) ||
			( /Macintosh/i.test( ua ) && navigator.maxTouchPoints > 1 );
		if ( ! isIos ) {
			return false;
		}
		const isOtherIosBrowser = /CriOS|FxiOS|EdgiOS|OPiOS|DuckDuckGo/i.test( ua );
		const isSafari = /Safari/i.test( ua ) && ! isOtherIosBrowser;
		if ( ! isSafari ) {
			return false;
		}
		const standaloneMedia =
			window.matchMedia && window.matchMedia( '(display-mode: standalone)' ).matches;
		return ! window.navigator.standalone && ! standaloneMedia;
	}

	function isSafeUrl( url ) {
		if ( typeof url !== 'string' || ! url ) {
			return false;
		}
		try {
			const parsed = new URL( url, window.location.origin );
			return parsed.protocol === 'https:' || parsed.protocol === 'http:';
		} catch ( err ) {
			return false;
		}
	}

	function getStoredTopics() {
		const raw = storage.get( STORAGE_KEYS.topics );
		if ( ! raw ) {
			return allTopicSlugs.slice();
		}
		try {
			const parsed = JSON.parse( raw );
			if ( ! Array.isArray( parsed ) ) {
				return allTopicSlugs.slice();
			}
			const validSet = new Set( allTopicSlugs );
			return parsed.filter( ( slug ) => typeof slug === 'string' && validSet.has( slug ) );
		} catch ( err ) {
			return allTopicSlugs.slice();
		}
	}

	function saveStoredTopics( topics ) {
		storage.set( STORAGE_KEYS.topics, JSON.stringify( topics ) );
	}

	function isWithinCooldown( storageKey ) {
		const dismissedAt = toInt( storage.get( storageKey ), 0 );
		if ( dismissedAt <= 0 ) {
			return false;
		}
		return Date.now() - dismissedAt < dismissCooldownMs;
	}

	function incrementPageviews() {
		const count = toInt( storage.get( STORAGE_KEYS.pageviews ), 0 ) + 1;
		storage.set( STORAGE_KEYS.pageviews, count );
		return count;
	}

	function waitForActiveServiceWorker( registration ) {
		if ( ! registration || registration.active ) {
			return Promise.resolve( registration );
		}

		const worker = registration.installing || registration.waiting;
		if ( ! worker ) {
			return Promise.resolve( registration );
		}

		return new Promise( ( resolve, reject ) => {
			let settled = false;
			const timerId = window.setTimeout( () => {
				if ( ! settled ) {
					settled = true;
					resolve( registration );
				}
			}, 10000 );

			worker.addEventListener( 'statechange', () => {
				if ( settled ) {
					return;
				}
				if ( worker.state === 'activated' ) {
					settled = true;
					window.clearTimeout( timerId );
					resolve( registration );
				} else if ( worker.state === 'redundant' ) {
					settled = true;
					window.clearTimeout( timerId );
					reject( new Error( 'Service worker became redundant before activation' ) );
				}
			} );
		} );
	}

	async function ensureServiceWorker() {
		if ( ! ( 'serviceWorker' in navigator ) || ! config.swUrl ) {
			return null;
		}
		if ( ! swRegistrationPromise ) {
			const scope = config.swScope || '/';
			swRegistrationPromise = ( async () => {
				let reg;
				try {
					reg = await navigator.serviceWorker.register( config.swUrl, { scope } );
				} catch ( err ) {
					if ( config.swFallbackUrl && config.swFallbackUrl !== config.swUrl ) {
						console.warn(
							'[OptiNotify] Primary SW URL failed, falling back to query endpoint:',
							err
						);
						reg = await navigator.serviceWorker.register( config.swFallbackUrl, {
							scope,
						} );
					} else {
						throw err;
					}
				}
				return waitForActiveServiceWorker( reg );
			} )().catch( ( err ) => {
				swRegistrationPromise = null;
				throw err;
			} );
		}
		return swRegistrationPromise;
	}

	async function ensureMessaging() {
		if ( messagingInstance ) {
			return messagingInstance;
		}
		if ( ! hasValidFirebaseConfig() || ! ( 'Notification' in window ) ) {
			return null;
		}
		const supported = await isSupported().catch( () => false );
		if ( ! supported ) {
			return null;
		}
		const app = initializeApp( {
			apiKey: firebaseCfg.apiKey,
			projectId: firebaseCfg.projectId,
			messagingSenderId: firebaseCfg.messagingSenderId,
			appId: firebaseCfg.appId,
		} );
		messagingInstance = getMessaging( app );
		return messagingInstance;
	}

	async function refreshNonce() {
		const refreshUrl = config.nonceRefreshUrl || config.sessionUrl || rest.session;
		if ( ! refreshUrl ) {
			return null;
		}
		const response = await fetch( refreshUrl, {
			method: 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { Accept: 'application/json' },
		} );
		if ( ! response.ok ) {
			return null;
		}
		const data = await response.json();
		const freshNonce =
			data && data.data && typeof data.data.nonce === 'string' && data.data.nonce
				? data.data.nonce
				: data && typeof data.nonce === 'string' && data.nonce
					? data.nonce
					: '';
		if ( freshNonce ) {
			currentNonce = freshNonce;
			return currentNonce;
		}
		return null;
	}

	async function postSubscribe( token, topics, allowRetry = true ) {
		const response = await fetch( rest.subscribe, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': currentNonce,
			},
			body: JSON.stringify( {
				token,
				platform: detectPlatform(),
				browser: detectBrowser(),
				topics,
			} ),
		} );

		if ( response.status === 403 && allowRetry ) {
			const freshNonce = await refreshNonce();
			if ( freshNonce ) {
				return postSubscribe( token, topics, false );
			}
		}

		if ( ! response.ok ) {
			throw new Error( 'Subscribe request failed (' + response.status + ')' );
		}

		return response.json();
	}

	async function patchPreferences( token, topics ) {
		const response = await fetch( rest.preferences, {
			method: 'PATCH',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { token, topics } ),
		} );
		if ( ! response.ok ) {
			throw new Error( 'Preferences request failed (' + response.status + ')' );
		}
		return response.json();
	}

	async function postUnsubscribe( token ) {
		const response = await fetch( rest.unsubscribe, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { token } ),
		} );
		if ( ! response.ok && response.status !== 404 ) {
			throw new Error( 'Unsubscribe request failed (' + response.status + ')' );
		}
		return true;
	}

	async function fetchRecent() {
		if ( recentCache !== null ) {
			return recentCache;
		}
		if ( ! rest.recent ) {
			return [];
		}
		const response = await fetch( rest.recent, {
			method: 'GET',
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
		} );
		if ( ! response.ok ) {
			throw new Error( 'Recent request failed (' + response.status + ')' );
		}
		const data = await response.json();
		recentCache = Array.isArray( data ) ? data : [];
		return recentCache;
	}

	function getCurrentState() {
		if ( ! ( 'Notification' in window ) || ! ( 'serviceWorker' in navigator ) ) {
			return 'unsupported';
		}
		if ( Notification.permission === 'denied' ) {
			return 'blocked';
		}
		if ( Notification.permission === 'granted' && storage.get( STORAGE_KEYS.token ) ) {
			return 'subscribed';
		}
		return 'unsubscribed';
	}

	async function subscribeFlow( topics ) {
		if ( ! ( 'Notification' in window ) ) {
			throw new Error( 'Notifications not supported' );
		}
		if ( ! hasValidFirebaseConfig() ) {
			throw new Error( 'Messaging unavailable' );
		}

		// Request permission before any async await so Safari/Firefox preserve the click gesture.
		const permission =
			Notification.permission === 'granted'
				? 'granted'
				: await Notification.requestPermission();

		if ( permission !== 'granted' ) {
			syncAllWidgets();
			return { subscribed: false, permission };
		}

		const messaging = await ensureMessaging();
		if ( ! messaging ) {
			throw new Error( 'Messaging unavailable' );
		}

		const swRegistration = await ensureServiceWorker();
		if ( ! swRegistration ) {
			throw new Error( 'Service worker registration unavailable' );
		}
		const token = await getToken( messaging, {
			vapidKey: config.vapidKey,
			serviceWorkerRegistration: swRegistration,
		} );

		if ( ! token ) {
			throw new Error( 'Failed to retrieve push token' );
		}

		await postSubscribe( token, topics );
		storage.set( STORAGE_KEYS.token, token );
		saveStoredTopics( topics );
		hidePrompt();
		syncAllWidgets();

		return { subscribed: true, token };
	}

	async function unsubscribeFlow() {
		const token = storage.get( STORAGE_KEYS.token );
		if ( token ) {
			await postUnsubscribe( token );
		}
		const messaging = messagingInstance || ( await ensureMessaging().catch( () => null ) );
		if ( messaging ) {
			await deleteToken( messaging ).catch( () => false );
		}
		storage.remove( STORAGE_KEYS.token );
		syncAllWidgets();
	}

	function showBellMessage( container, text, isError = false ) {
		const el = container.querySelector( '.optinotify-bell__message' );
		if ( ! el ) {
			return;
		}
		if ( ! text ) {
			el.textContent = '';
			el.hidden = true;
			el.classList.remove( 'is-error' );
			return;
		}
		el.textContent = text;
		el.hidden = false;
		el.classList.toggle( 'is-error', Boolean( isError ) );
	}

	function syncAllWidgets() {
		const state = getCurrentState();
		const topics = new Set( getStoredTopics() );

		document.querySelectorAll( '[data-optinotify-bell]' ).forEach( ( bell ) => {
			const statusEl = bell.querySelector( '.optinotify-bell__status' );
			const badgeEl = bell.querySelector( '.optinotify-bell__badge' );
			const subBtn = bell.querySelector( '.optinotify-bell__subscribe-btn' );
			const unsubBtn = bell.querySelector( '.optinotify-bell__unsubscribe-btn' );

			if ( statusEl ) {
				statusEl.dataset.optinotifyStatus = state;
				if ( state === 'subscribed' ) {
					statusEl.textContent = i18n.subscribed || 'Subscribed';
				} else if ( state === 'blocked' ) {
					statusEl.textContent = i18n.blocked || 'Blocked in browser';
				} else if ( state === 'unsupported' ) {
					statusEl.textContent = i18n.unsupported || 'Unsupported browser';
				} else {
					statusEl.textContent = i18n.notSubscribed || 'Not subscribed';
				}
			}

			if ( badgeEl ) {
				badgeEl.classList.toggle( 'is-active', state === 'subscribed' );
			}

			if ( subBtn ) {
				subBtn.hidden =
					state === 'subscribed' || state === 'blocked' || state === 'unsupported';
				subBtn.disabled = ! hasValidFirebaseConfig();
			}

			if ( unsubBtn ) {
				unsubBtn.hidden = state !== 'subscribed';
			}

			bell.querySelectorAll( '.optinotify-bell__topic-checkbox' ).forEach( ( checkbox ) => {
				checkbox.checked = topics.has( checkbox.value );
			} );
		} );

		document.querySelectorAll( '.optinotify-prompt__topic-checkbox' ).forEach( ( checkbox ) => {
			checkbox.checked = topics.has( checkbox.value );
		} );
	}

	function renderRecentItems( target, items ) {
		target.textContent = '';

		if ( ! items.length ) {
			const empty = document.createElement( 'p' );
			empty.className = 'optinotify-bell__empty';
			empty.textContent = i18n.noRecent || 'No recent notifications yet.';
			target.appendChild( empty );
			return;
		}

		const list = document.createElement( 'ul' );
		list.className = 'optinotify-bell__recent-list';

		items.forEach( ( item ) => {
			const li = document.createElement( 'li' );
			li.className = 'optinotify-bell__recent-item';

			const wrapper = isSafeUrl( item.target_url )
				? document.createElement( 'a' )
				: document.createElement( 'div' );
			wrapper.className = 'optinotify-bell__recent-link';
			if ( wrapper.tagName === 'A' ) {
				wrapper.href = item.target_url;
				wrapper.rel = 'noopener noreferrer';
			}

			if ( isSafeUrl( item.image_url ) ) {
				const img = document.createElement( 'img' );
				img.className = 'optinotify-bell__recent-img';
				img.src = item.image_url;
				img.alt = '';
				img.width = 40;
				img.height = 40;
				img.loading = 'lazy';
				wrapper.appendChild( img );
			}

			const bodyWrap = document.createElement( 'div' );
			bodyWrap.className = 'optinotify-bell__recent-copy';

			const title = document.createElement( 'div' );
			title.className = 'optinotify-bell__recent-title';
			title.textContent = String( item.title || '' );
			bodyWrap.appendChild( title );

			if ( item.body ) {
				const body = document.createElement( 'div' );
				body.className = 'optinotify-bell__recent-body';
				body.textContent = String( item.body );
				bodyWrap.appendChild( body );
			}

			if ( item.created_at ) {
				const time = document.createElement( 'time' );
				time.className = 'optinotify-bell__recent-time';
				time.textContent = String( item.created_at ).slice( 0, 10 );
				bodyWrap.appendChild( time );
			}

			wrapper.appendChild( bodyWrap );
			li.appendChild( wrapper );
			list.appendChild( li );
		} );

		target.appendChild( list );
	}

	async function loadRecentIntoBell( bell ) {
		const target = bell.querySelector( '[data-optinotify-recent]' );
		if ( ! target ) {
			return;
		}
		try {
			const items = await fetchRecent();
			renderRecentItems( target, items );
		} catch ( err ) {
			target.textContent = '';
			const msg = document.createElement( 'p' );
			msg.className = 'optinotify-bell__empty';
			msg.textContent = i18n.recentError || 'Could not load recent notifications.';
			target.appendChild( msg );
		}
	}

	function initBellWidgets() {
		const bells = document.querySelectorAll( '[data-optinotify-bell]' );
		if ( ! bells.length ) {
			return;
		}

		const closeAll = ( except ) => {
			bells.forEach( ( b ) => {
				if ( b === except ) {
					return;
				}
				const toggle = b.querySelector( '.optinotify-bell__toggle' );
				const popover = b.querySelector( '.optinotify-bell__popover' );
				if ( toggle ) {
					toggle.setAttribute( 'aria-expanded', 'false' );
				}
				if ( popover ) {
					popover.hidden = true;
				}
			} );
		};

		bells.forEach( ( bell ) => {
			const toggle = bell.querySelector( '.optinotify-bell__toggle' );
			const popover = bell.querySelector( '.optinotify-bell__popover' );
			const subBtn = bell.querySelector( '.optinotify-bell__subscribe-btn' );
			const unsubBtn = bell.querySelector( '.optinotify-bell__unsubscribe-btn' );

			if ( toggle && popover ) {
				toggle.addEventListener( 'click', ( event ) => {
					event.stopPropagation();
					const isOpen = ! popover.hidden;
					closeAll( bell );
					popover.hidden = isOpen;
					toggle.setAttribute( 'aria-expanded', String( ! isOpen ) );
					if ( ! isOpen ) {
						loadRecentIntoBell( bell );
					}
				} );
			}

			if ( subBtn ) {
				subBtn.addEventListener( 'click', async () => {
					const selectedTopics = Array.from(
						bell.querySelectorAll( '.optinotify-bell__topic-checkbox:checked' )
					).map( ( el ) => el.value );

					subBtn.disabled = true;
					showBellMessage( bell, i18n.saving || 'Saving…' );
					try {
						const result = await subscribeFlow( selectedTopics );
						if ( result.subscribed ) {
							showBellMessage( bell, '' );
						} else {
							showBellMessage( bell, i18n.blocked || 'Blocked in browser', true );
						}
					} catch ( err ) {
						showBellMessage(
							bell,
							i18n.subscribeError || 'Could not enable notifications. Please try again.',
							true
						);
					} finally {
						subBtn.disabled = ! hasValidFirebaseConfig();
					}
				} );
			}

			if ( unsubBtn ) {
				unsubBtn.addEventListener( 'click', async () => {
					unsubBtn.disabled = true;
					showBellMessage( bell, i18n.saving || 'Saving…' );
					try {
						await unsubscribeFlow();
						showBellMessage(
							bell,
							i18n.unsubscribedToast || 'You have unsubscribed from notifications.'
						);
					} catch ( err ) {
						showBellMessage(
							bell,
							i18n.subscribeError || 'Could not update subscription.',
							true
						);
					} finally {
						unsubBtn.disabled = false;
					}
				} );
			}

			bell.querySelectorAll( '.optinotify-bell__topic-checkbox' ).forEach( ( checkbox ) => {
				checkbox.addEventListener( 'change', async () => {
					const selectedTopics = Array.from(
						bell.querySelectorAll( '.optinotify-bell__topic-checkbox:checked' )
					).map( ( el ) => el.value );

					saveStoredTopics( selectedTopics );
					syncAllWidgets();

					const token = storage.get( STORAGE_KEYS.token );
					if ( token && getCurrentState() === 'subscribed' ) {
						try {
							await patchPreferences( token, selectedTopics );
							showBellMessage( bell, i18n.preferencesSaved || 'Preferences saved.' );
						} catch ( err ) {
							showBellMessage(
								bell,
								i18n.subscribeError || 'Could not save preferences.',
								true
							);
						}
					}
				} );
			} );
		} );

		document.addEventListener( 'click', ( event ) => {
			const target = event.target;
			if ( ! target || ! target.closest || ! target.closest( '[data-optinotify-bell]' ) ) {
				closeAll( null );
			}
		} );

		document.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' ) {
				closeAll( null );
			}
		} );
	}

	function showPrompt() {
		if ( promptShown ) {
			return;
		}
		const prompt = document.getElementById( 'optinotify-prompt' );
		if ( ! prompt || getCurrentState() !== 'unsubscribed' ) {
			return;
		}
		promptShown = true;
		prompt.hidden = false;
	}

	function hidePrompt() {
		const prompt = document.getElementById( 'optinotify-prompt' );
		if ( prompt ) {
			prompt.hidden = true;
		}
	}

	function dismissPrompt() {
		storage.set( STORAGE_KEYS.dismissedAt, Date.now() );
		hidePrompt();
	}

	function initPrompt( pageviews ) {
		if ( ! hasValidFirebaseConfig() || ! ( 'Notification' in window ) ) {
			return;
		}
		if ( Notification.permission !== 'default' || isWithinCooldown( STORAGE_KEYS.dismissedAt ) ) {
			return;
		}

		if ( optinMode === 'cold' ) {
			subscribeFlow( getStoredTopics() ).catch( () => {
				// Browser may block unprompted calls; swallow quietly.
			} );
			return;
		}

		if ( optinMode !== 'slide_in' && optinMode !== 'modal' ) {
			return;
		}

		const prompt = document.getElementById( 'optinotify-prompt' );
		if ( ! prompt ) {
			return;
		}

		prompt.querySelectorAll( '[data-optinotify-dismiss]' ).forEach( ( btn ) => {
			btn.addEventListener( 'click', dismissPrompt );
		} );

		const allowBtn = prompt.querySelector( '.optinotify-prompt__allow' );
		if ( allowBtn ) {
			allowBtn.addEventListener( 'click', async () => {
				const selectedTopics = Array.from(
					prompt.querySelectorAll( '.optinotify-prompt__topic-checkbox:checked' )
				).map( ( el ) => el.value );

				allowBtn.disabled = true;
				try {
					await subscribeFlow( selectedTopics );
				} catch ( err ) {
					console.error( '[OptiNotify] Subscription failed:', err );
					hidePrompt();
				} finally {
					allowBtn.disabled = false;
				}
			} );
		}

		if ( pageviews < slideInPageviews ) {
			return;
		}

		let timerId = null;
		const cleanup = () => {
			if ( timerId !== null ) {
				window.clearTimeout( timerId );
				timerId = null;
			}
			window.removeEventListener( 'scroll', onScroll );
		};

		const trigger = () => {
			cleanup();
			showPrompt();
		};

		const onScroll = () => {
			const doc = document.documentElement;
			const maxScroll = doc.scrollHeight - window.innerHeight;
			if ( maxScroll <= 0 ) {
				return;
			}
			const pct = ( window.scrollY / maxScroll ) * 100;
			if ( pct >= slideInScroll ) {
				trigger();
			}
		};

		if ( slideInScroll > 0 ) {
			window.addEventListener( 'scroll', onScroll, { passive: true } );
		}

		timerId = window.setTimeout( trigger, slideInDelay * 1000 );
	}

	function initIosPwaGuide() {
		if ( ! iosPwaGuideEnabled || ! isIosSafariNonStandalone() ) {
			return;
		}
		if ( isWithinCooldown( STORAGE_KEYS.iosDismissedAt ) ) {
			return;
		}
		const guide = document.getElementById( 'optinotify-ios-guide' );
		if ( ! guide ) {
			return;
		}

		guide.querySelectorAll( '[data-optinotify-ios-dismiss]' ).forEach( ( btn ) => {
			btn.addEventListener( 'click', () => {
				storage.set( STORAGE_KEYS.iosDismissedAt, Date.now() );
				guide.hidden = true;
			} );
		} );

		window.setTimeout( () => {
			guide.hidden = false;
		}, 1000 );
	}

	function boot() {
		const pageviews = incrementPageviews();
		syncAllWidgets();
		initBellWidgets();
		initIosPwaGuide();

		if ( isIosSafariNonStandalone() ) {
			return;
		}

		if ( hasValidFirebaseConfig() && 'serviceWorker' in navigator ) {
			ensureServiceWorker().catch( () => {
				// Registration failure will be retried on user interaction.
			} );

			if (
				'Notification' in window &&
				Notification.permission === 'granted' &&
				! storage.get( STORAGE_KEYS.token )
			) {
				subscribeFlow( getStoredTopics() ).catch( ( err ) => {
					console.error( '[OptiNotify] Auto-sync token failed:', err );
				} );
			}
		}

		initPrompt( pageviews );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
