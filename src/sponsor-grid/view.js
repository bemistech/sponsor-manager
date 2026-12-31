/**
 * Report ad views and clicks, and rotate overflow ads.
 * Rotation pauses while hovered, focused, hidden, or reduced-motion.
 */
( function () {
	const INITIAL_DELAY_MS = 120000;
	const INTERVAL_MS = 120000;
	const SWAP_MS = 350;
	const VIEW_MS = 1000;
	const SWAP_EVENT = 'sponsor-manager:swap';
	const TRACK_EVENT = 'sponsor-manager:track';

	function weightedPick( ads, excludeIds ) {
		const pool = ads.filter( ( ad ) => ! excludeIds.includes( ad.id ) );
		if ( ! pool.length ) {
			return null;
		}

		const totalWeight = pool.reduce(
			( sum, ad ) => sum + Math.max( 1, ad.priority || 1 ),
			0
		);
		let roll = Math.random() * totalWeight;

		for ( const ad of pool ) {
			roll -= Math.max( 1, ad.priority || 1 );
			if ( roll <= 0 ) {
				return ad;
			}
		}

		return pool[ pool.length - 1 ];
	}

	function escapeHtml( value ) {
		return String( value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	function renderAdMarkup( ad, newTabLabel, sizes ) {
		const title = escapeHtml( ad.title || '' );
		const link = escapeHtml( ad.link );
		const responsive = ad.srcset
			? ` srcset="${ escapeHtml( ad.srcset ) }" sizes="${ escapeHtml( sizes || 'auto, 100vw' ) }"`
			: '';
		const image = ad.image
			? `<img class="sponsor-manager-grid__item-image" src="${ escapeHtml( ad.image ) }"${ responsive } alt="${ title }" width="${ parseInt( ad.width, 10 ) || 16 }" height="${ parseInt( ad.height, 10 ) || 9 }" loading="lazy" decoding="async" />`
			: `<span class="sponsor-manager-grid__item-fallback">${ title }</span>`;

		return `<a class="sponsor-manager-grid__item" href="${ link }" target="_blank" rel="noopener noreferrer sponsored">${ image }<span class="screen-reader-text">${ escapeHtml( newTabLabel ) }</span></a>`;
	}

	function getSlots( container ) {
		return Array.from(
			container.querySelectorAll( '.sponsor-manager-grid__slot' )
		);
	}

	function getVisibleIds( slots ) {
		return slots.map( ( slot ) => parseInt( slot.dataset.adId, 10 ) );
	}

	function prefersReducedMotion() {
		return (
			window.matchMedia &&
			window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches
		);
	}

	/**
	 * Report sponsor_view and sponsor_click as a browser event, plus the data layer
	 * (Google Tag Manager) or gtag (Google Analytics), whichever the Tracking tab picks.
	 * A view is half the ad on screen for one second, counted once per showing.
	 *
	 * @param {HTMLElement} container Sponsors block.
	 */
	function initTracking( container ) {
		function track( event, slot ) {
			const details = {
				sponsor_placement: container.dataset.sponsorPlacement || '',
				sponsor_ad: slot.dataset.adName || '',
				sponsor_ad_id: slot.dataset.adId || '',
			};
			const destination = container.dataset.sponsorTracking;

			if ( destination === 'gtm' ) {
				window.dataLayer = window.dataLayer || [];
				window.dataLayer.push( { event, ...details } );
			} else if (
				destination === 'ga' &&
				typeof window.gtag === 'function'
			) {
				window.gtag( 'event', event, details );
			}

			slot.dispatchEvent(
				new window.CustomEvent( TRACK_EVENT, {
					bubbles: true,
					detail: { event, ...details },
				} )
			);
		}

		function onClick( event ) {
			// auxclick also fires for right-clicks; only a middle-click opens the ad.
			if ( event.type === 'auxclick' && event.button !== 1 ) {
				return;
			}
			const link = event.target.closest( '.sponsor-manager-grid__item' );
			if ( link ) {
				track(
					'sponsor_click',
					link.closest( '.sponsor-manager-grid__slot' )
				);
			}
		}
		container.addEventListener( 'click', onClick );
		container.addEventListener( 'auxclick', onClick );

		if ( ! window.IntersectionObserver ) {
			return;
		}

		const timers = new Map();

		function startTimer( slot ) {
			window.clearTimeout( timers.get( slot ) );
			timers.set(
				slot,
				window.setTimeout( () => {
					if ( document.hidden ) {
						startTimer( slot );
						return;
					}
					observer.unobserve( slot );
					track( 'sponsor_view', slot );
				}, VIEW_MS )
			);
		}

		const observer = new window.IntersectionObserver(
			( entries ) => {
				entries.forEach( ( { target, intersectionRatio } ) => {
					if ( intersectionRatio >= 0.5 ) {
						startTimer( target );
					} else {
						window.clearTimeout( timers.get( target ) );
					}
				} );
			},
			{ threshold: 0.5 }
		);

		getSlots( container ).forEach( ( slot ) => observer.observe( slot ) );

		// A swapped-in ad is a new showing.
		container.addEventListener( SWAP_EVENT, ( { target } ) => {
			window.clearTimeout( timers.get( target ) );
			observer.unobserve( target );
			observer.observe( target );
		} );
	}

	function initRotation( container ) {
		if ( container.dataset.sponsorRotate !== '1' ) {
			return;
		}

		let pool;
		try {
			pool = JSON.parse( container.dataset.sponsorPool || '[]' );
		} catch ( error ) {
			return;
		}

		const slots = getSlots( container );
		if ( ! Array.isArray( pool ) || pool.length <= slots.length ) {
			return;
		}

		const newTabLabel =
			container.dataset.sponsorNewTab || '(opens in a new tab)';

		let holdPaused = false;
		let intervalId = null;
		let timeoutId = null;

		const started = Date.now();
		slots.forEach( ( slot ) => {
			slot.dataset.shownAt = String( started );
		} );

		function isPaused() {
			return holdPaused || document.hidden || prefersReducedMotion();
		}

		function swapOldestOverflow() {
			if ( isPaused() ) {
				return;
			}

			const currentSlots = getSlots( container );
			if ( ! currentSlots.length ) {
				return;
			}

			const overflow = pool.length - currentSlots.length;
			if ( overflow <= 0 ) {
				return;
			}

			const swapCount = Math.min( overflow, currentSlots.length );
			const now = Date.now();
			const ranked = currentSlots
				.filter( ( slot ) => ! slot.matches( ':focus-within' ) )
				.sort( ( a, b ) => {
					return (
						Number( a.dataset.shownAt || 0 ) -
						Number( b.dataset.shownAt || 0 )
					);
				} );
			const outgoing = ranked.slice( 0, swapCount );
			const excludeIds = getVisibleIds( currentSlots );
			const updates = [];

			outgoing.forEach( ( slot ) => {
				const replacement = weightedPick( pool, excludeIds );
				if ( ! replacement ) {
					return;
				}
				excludeIds.push( replacement.id );
				updates.push( { slot, replacement } );
				slot.classList.add( 'is-swapping' );
			} );

			if ( ! updates.length ) {
				return;
			}

			window.setTimeout( () => {
				if ( isPaused() ) {
					updates.forEach( ( { slot } ) => {
						slot.classList.remove( 'is-swapping' );
					} );
					return;
				}
				updates.forEach( ( { slot, replacement } ) => {
					if ( slot.matches( ':focus-within' ) ) {
						slot.classList.remove( 'is-swapping' );
						return;
					}
					const title = replacement.title || 'Sponsor';
					slot.dataset.adId = String( replacement.id );
					slot.dataset.adName = replacement.title || '';
					slot.dataset.shownAt = String( now );
					slot.innerHTML = renderAdMarkup(
						{ ...replacement, title },
						newTabLabel,
						container.dataset.sponsorSizes
					);
					slot.classList.remove( 'is-swapping' );
					slot.dispatchEvent(
						new window.CustomEvent( SWAP_EVENT, { bubbles: true } )
					);
				} );
			}, SWAP_MS );
		}

		function stopTimers() {
			if ( timeoutId ) {
				window.clearTimeout( timeoutId );
				timeoutId = null;
			}
			if ( intervalId ) {
				window.clearInterval( intervalId );
				intervalId = null;
			}
		}

		function startTimers() {
			stopTimers();
			if ( isPaused() ) {
				return;
			}
			const initialDelay = parseInt(
				container.dataset.sponsorInitialMs || String( INITIAL_DELAY_MS ),
				10
			);
			const interval = parseInt(
				container.dataset.sponsorIntervalMs || String( INTERVAL_MS ),
				10
			);
			timeoutId = window.setTimeout( () => {
				swapOldestOverflow();
				intervalId = window.setInterval( swapOldestOverflow, interval );
			}, initialDelay );
		}

		function refreshTimers() {
			if ( isPaused() ) {
				stopTimers();
			} else {
				startTimers();
			}
		}

		container.addEventListener( 'mouseenter', () => {
			holdPaused = true;
			refreshTimers();
		} );
		container.addEventListener( 'mouseleave', () => {
			holdPaused = false;
			refreshTimers();
		} );
		container.addEventListener( 'focusin', () => {
			holdPaused = true;
			refreshTimers();
		} );
		container.addEventListener( 'focusout', ( event ) => {
			if ( container.contains( event.relatedTarget ) ) {
				return;
			}
			holdPaused = false;
			refreshTimers();
		} );

		document.addEventListener( 'visibilitychange', refreshTimers );

		if ( window.matchMedia ) {
			const motion = window.matchMedia( '(prefers-reduced-motion: reduce)' );
			if ( motion.addEventListener ) {
				motion.addEventListener( 'change', refreshTimers );
			} else if ( motion.addListener ) {
				motion.addListener( refreshTimers );
			}
		}

		if ( ! isPaused() ) {
			startTimers();
		}
	}

	document
		.querySelectorAll( '.sponsor-manager-grid' )
		.forEach( ( container ) => {
			initTracking( container );
			initRotation( container );
		} );
}() );
