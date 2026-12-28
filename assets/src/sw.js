/* global self, clients */
( function () {
	'use strict';

	const DEFAULT_EVENT_TIMEOUT_MS = 1500;

	function getConfig() {
		return self.OPTINOTIFY_CONFIG && typeof self.OPTINOTIFY_CONFIG === 'object'
			? self.OPTINOTIFY_CONFIG
			: {};
	}

	function isSafeHttpUrl( value ) {
		if ( typeof value !== 'string' || ! value ) {
			return false;
		}
		try {
			const parsed = new URL( value, self.location.origin );
			return parsed.protocol === 'https:' || parsed.protocol === 'http:';
		} catch ( err ) {
			return false;
		}
	}

	function parsePushPayload( event ) {
		if ( ! event || ! event.data ) {
			return null;
		}
		try {
			return event.data.json();
		} catch ( err ) {
			try {
				const text = event.data.text();
				return { notification: { body: text }, data: {} };
			} catch ( textErr ) {
				return null;
			}
		}
	}

	self.addEventListener( 'install', () => {
		self.skipWaiting();
	} );

	self.addEventListener( 'activate', ( event ) => {
		event.waitUntil( self.clients.claim() );
	} );

	self.addEventListener( 'push', ( event ) => {
		const payload = parsePushPayload( event );
		if ( ! payload ) {
			return;
		}

		const cfg = getConfig();
		const notification =
			payload.notification && typeof payload.notification === 'object'
				? payload.notification
				: {};
		const webpushNotification =
			payload.webpush &&
			payload.webpush.notification &&
			typeof payload.webpush.notification === 'object'
				? payload.webpush.notification
				: {};
		const data = payload.data && typeof payload.data === 'object' ? payload.data : {};

		const title = notification.title || data.title || 'Notification';
		const targetUrl =
			data.target_url ||
			( payload.webpush &&
				payload.webpush.fcm_options &&
				payload.webpush.fcm_options.link ) ||
			( payload.fcmOptions && payload.fcmOptions.link ) ||
			self.location.origin + '/';

		const options = {
			body: notification.body || data.body || '',
			icon: webpushNotification.icon || notification.icon || cfg.icon || undefined,
			badge: webpushNotification.badge || notification.badge || cfg.badge || undefined,
			image: webpushNotification.image || notification.image || data.image || undefined,
			requireInteraction: Boolean(
				webpushNotification.requireInteraction ??
					notification.requireInteraction ??
					false
			),
			data: {
				campaign_id: data.campaign_id ? String( data.campaign_id ) : '',
				subscriber_id: data.subscriber_id ? String( data.subscriber_id ) : '',
				event_sig: data.event_sig ? String( data.event_sig ) : '',
				is_test: data.is_test ? String( data.is_test ) : '0',
				target_url: isSafeHttpUrl( targetUrl ) ? targetUrl : self.location.origin + '/',
			},
		};

		event.waitUntil( self.registration.showNotification( title, options ) );
	} );

	async function trackClickEvent( data ) {
		const cfg = getConfig();
		const eventUrl = cfg.eventUrl;
		if ( ! eventUrl || ! isSafeHttpUrl( eventUrl ) ) {
			return;
		}
		if ( data.is_test === '1' ) {
			return;
		}

		const campaignId = Number.parseInt( data.campaign_id, 10 );
		const subscriberId = Number.parseInt( data.subscriber_id, 10 );
		const sig = typeof data.event_sig === 'string' ? data.event_sig : '';

		if ( ! campaignId || ! subscriberId || ! sig ) {
			return;
		}

		const controller =
			typeof AbortController !== 'undefined' ? new AbortController() : null;
		const timerId = controller
			? self.setTimeout( () => controller.abort(), DEFAULT_EVENT_TIMEOUT_MS )
			: null;

		try {
			await fetch( eventUrl, {
				method: 'POST',
				credentials: 'include',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					campaign_id: campaignId,
					subscriber_id: subscriberId,
					sig,
					event_type: 'clicked',
				} ),
				signal: controller ? controller.signal : undefined,
			} );
		} catch ( err ) {
			// Swallow network/timeout errors so notification navigation always completes.
		} finally {
			if ( timerId !== null ) {
				self.clearTimeout( timerId );
			}
		}
	}

	async function openTargetUrl( targetUrl ) {
		const safeUrl = isSafeHttpUrl( targetUrl ) ? targetUrl : self.location.origin + '/';
		const windowClients = await clients.matchAll( {
			type: 'window',
			includeUncontrolled: true,
		} );

		for ( const client of windowClients ) {
			if ( client.url === safeUrl && typeof client.focus === 'function' ) {
				return client.focus();
			}
		}

		if ( typeof clients.openWindow === 'function' ) {
			return clients.openWindow( safeUrl );
		}

		return undefined;
	}

	self.addEventListener( 'notificationclick', ( event ) => {
		event.notification.close();

		const data =
			event.notification && event.notification.data && typeof event.notification.data === 'object'
				? event.notification.data
				: {};

		const targetUrl = data.target_url || self.location.origin + '/';

		event.waitUntil(
			( async () => {
				await trackClickEvent( data );
				await openTargetUrl( targetUrl );
			} )()
		);
	} );
} )();
