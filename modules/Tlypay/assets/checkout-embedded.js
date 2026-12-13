/** Open the Widget for the invoice on its authenticated checkout page. */
( function () {
	const config = window.tlypayFOSSBillingEmbedded;
	if ( ! config || typeof config.scriptUrl !== 'string' ) {
		return;
	}
	const timeoutMs = Number( config.timeoutMs );
	const paidStatuses = Array.isArray( config.paidStatuses )
		? config.paidStatuses
		: [];

	let widget = null;
	let pending = null;
	let openSeq = 0;

	const valid = ( candidate ) =>
		!! candidate &&
		candidate.contractVersion === 1 &&
		typeof candidate.open === 'function' &&
		typeof candidate.close === 'function';

	function settleGlobal() {
		if ( widget ) {
			window.CryptoPay = widget;
		} else {
			delete window.CryptoPay;
		}
	}

	function load() {
		if ( widget ) {
			return Promise.resolve( widget );
		}
		if ( pending ) {
			return pending.promise;
		}
		if ( window.CryptoPay !== undefined ) {
			return Promise.reject( new Error( 'Widget namespace is in use' ) );
		}
		const script = document.createElement( 'script' );
		const attempt = { script, timer: 0, promise: null };
		attempt.promise = new Promise( ( resolve, reject ) => {
			const fail = ( error ) => {
				window.clearTimeout( attempt.timer );
				script.remove();
				pending = null;
				settleGlobal();
				reject( error );
			};
			attempt.timer = window.setTimeout( () => {
				if ( pending === attempt ) {
					fail( new Error( 'Widget timeout' ) );
				}
			}, timeoutMs );
			script.src = config.scriptUrl;
			script.async = true;
			script.referrerPolicy = 'no-referrer';
			script.onload = () => {
				if ( pending !== attempt ) {
					settleGlobal();
					return;
				}
				window.clearTimeout( attempt.timer );
				const candidate = window.CryptoPay;
				if ( ! valid( candidate ) ) {
					delete window.CryptoPay;
					script.remove();
					pending = null;
					reject( new Error( 'Widget contract is unavailable' ) );
					return;
				}
				widget = candidate;
				pending = null;
				resolve( candidate );
			};
			script.onerror = () => {
				if ( pending === attempt ) {
					fail( new Error( 'Widget load failed' ) );
				}
			};
		} );
		pending = attempt;
		document.head.appendChild( script );
		return attempt.promise;
	}

	/**
	 * Opens one Payment and resolves with the close outcome `{ paymentStatus }`.
	 *
	 * Rejects when the Widget cannot load, open or mount within the deadline; a stale open that
	 * resolves after its deadline closes only the overlay it produced.
	 *
	 * @param {string}   paymentId Public Payment ID.
	 * @param {Function} onMounted Called once the overlay is shown.
	 * @return {Promise<{paymentStatus: (string|null)}>} Close outcome.
	 */
	function open( paymentId, onMounted ) {
		const seq = ++openSeq;
		return new Promise( ( resolve, reject ) => {
			let expired = false;
			let closed = false;
			const timer = window.setTimeout( () => {
				expired = true;
				if ( seq === openSeq && widget ) {
					widget.close();
				}
				reject( new Error( 'Widget open timeout' ) );
			}, timeoutMs );
			const onClose = ( outcome ) => {
				if ( closed || expired ) {
					return;
				}
				closed = true;
				resolve( {
					paymentStatus:
						outcome && typeof outcome.paymentStatus === 'string'
							? outcome.paymentStatus
							: null,
				} );
			};
			load()
				.then( ( api ) => api.open( { paymentId, onClose } ) )
				.then(
					() => {
						if ( expired ) {
							if ( seq === openSeq && widget ) {
								widget.close();
							}
							return;
						}
						window.clearTimeout( timer );
						if ( typeof onMounted === 'function' ) {
							onMounted();
						}
					},
					( error ) => {
						window.clearTimeout( timer );
						if ( ! expired ) {
							reject( error );
						}
					}
				);
		} );
	}

	const paid = ( paymentStatus ) => paidStatuses.includes( paymentStatus );

	const hosted = document.getElementById( 'tlypay-fb-hosted' );
	const button = document.getElementById( 'tlypay-fb-open' );
	const closedNotice = document.getElementById( 'tlypay-fb-closed' );
	if ( ! hosted || ! button ) {
		return;
	}
	const paymentId = new URLSearchParams(
		new URL( hosted.href ).hash.slice( 1 )
	).get( 'payment_id' );
	const header = button.closest( '.card' )?.querySelector( '.card-header' );
	const heading = header?.querySelector( 'h1' );
	const subtitle = header?.querySelector( 'p' );
	function setHeading( title ) {
		document.title = title;
		if ( heading ) {
			heading.textContent = title;
			if ( subtitle ) {
				subtitle.hidden = true;
			}
		}
	}
	const label = button.textContent;
	function ready() {
		button.removeAttribute( 'aria-busy' );
		button.textContent = label;
	}
	function launch() {
		if ( button.disabled ) {
			return;
		}
		setHeading( 'Pay your invoice' );
		closedNotice.hidden = true;
		button.disabled = true;
		button.hidden = false;
		button.setAttribute( 'aria-busy', 'true' );
		button.textContent = config.opening;
		open( paymentId, ready ).then(
			( outcome ) => {
				ready();
				if ( paid( outcome.paymentStatus ) ) {
					window.location.assign( config.returnUrl );
				} else {
					closedNotice.hidden = false;
					const stillOpen = [ 'open', 'partially_paid' ].includes( outcome.paymentStatus );
					setHeading( stillOpen ? 'Payment is still open' : 'Payment window closed' );
					closedNotice.textContent = stillOpen
						? 'Reopen the payment window to finish paying.'
						: 'Return to your invoice to check its status.';
					button.disabled = false;
					button.focus();
				}
			},
			() => {
				ready();
				button.disabled = false;
				window.location.assign( hosted.href );
			}
		);
	}
	button.addEventListener( 'click', launch );
	launch();
} )();
