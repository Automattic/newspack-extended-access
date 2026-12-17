/**
 * Newspack SwG Library.
 *
 * Initializes GAA and defines required callbacks to
 * register / login to site via SwG, check post status
 * and unlock article.
 *
 * @link   https://www.newspack.com
 * @file   This files defines SwG required methods and callback for Newspack specific functionality.
 * @author Newspack
 * @since  1.0
 * /

/**
 * Parses JWT token and converts into equivalent JSON object.
 *
 * @param {string} token JWT Token to be parse.
 * @returns {Object} Parsed JWT as JSON Object.
 */
function parseJwt(token) {
	var base64Url = token.split('.')[1];
	var base64 = base64Url.replace(/-/g, '+').replace(/_/g, '/');
	var jsonPayload = decodeURIComponent(
		window.atob(base64).split('').map(
			function (c) {
				return '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2);
			}
		).join('')
	);

	return JSON.parse(jsonPayload);
}

/**
 * How long a click or key press keeps a page user-activated: five seconds in
 * Chrome and Firefox. See `showPaywall`.
 */
var TRANSIENT_ACTIVATION_MS = 5000;

/**
 * When the reader last clicked, tapped or pressed a key on this page itself.
 * Input inside Google's cross-origin CTA frame never reaches this document,
 * which is what lets `showPaywall` tell the two apart. This script loads
 * async, so input before it ran went unseen: it starts as if input had just
 * happened.
 */
var lastPageInputAt = performance.now();
[ 'pointerdown', 'keydown' ].forEach( ( type ) => {
	window.addEventListener( type, () => {
		lastPageInputAt = performance.now();
	}, true );
} );
// Focus leaves the page when the reader clicks or tabs into the CTA, and the
// activation that follows is the CTA's, however recent the page input. Focus
// moving into another frame, such as an ad, clears it too.
window.addEventListener( 'blur', () => {
	lastPageInputAt = -Infinity;
} );

/**
 * Initializes GaaMetering for SwG.
 */
function initGaaMetering() {
	if ( window.newspackGaaMeteringStarted ) {
		return;
	}
	window.newspackGaaMeteringStarted = true;

	/**
	 * Referrers to be allowed.
	 */
	const allowedReferrers = authenticationSettings.allowedReferrers;

	/**
	 * Base URL for this plugin's REST namespace, localized from `rest_url()` so
	 * it carries the site's port, subdirectory and permalink structure. Always
	 * ends with a slash.
	 */
	const restURL = authenticationSettings.restURL;

	/**
	 * Calls one of this plugin's REST endpoints and returns its parsed body.
	 *
	 * Rejects on a non-2xx status so callers cannot mistake an error body for a
	 * userState, and adopts the nonce each response carries. Both userState
	 * endpoints re-issue the reader's session, which invalidates the nonce the
	 * page was rendered with — without adopting the new one, every later call
	 * fails its nonce check.
	 *
	 * @param {string} endpoint Endpoint path, relative to the plugin's REST namespace.
	 * @param {Object} options Additional fetch options.
	 * @returns {Promise<Object>} Parsed JSON body.
	 */
	function fetchFromRestAPI(endpoint, options = {}) {
		return fetch(
			`${restURL}${endpoint}`,
			Object.assign(
				{ cache: 'no-store', credentials: 'same-origin' },
				options,
				{
					headers: Object.assign(
						{
							'X-WP-Nonce': authenticationSettings.nonce,
							'X-WP-Post-ID': authenticationSettings.postID
						},
						options.headers || {}
					)
				}
			)
		).then(
			response => {
				const refreshedNonce = response.headers.get('X-WP-Nonce');
				if (refreshedNonce) {
					authenticationSettings.nonce = refreshedNonce;
				}
				if (!response.ok) {
					const error = new Error(`Extended Access request to ${endpoint} failed with status ${response.status}.`);
					error.status = response.status;
					throw error;
				}
				return response.json();
			}
		);
	}

	/**
	 * Sends the reader to the login page, to return to this article afterwards.
	 */
	function redirectToLogin() {
		// Capture the full URL, including query parameters, to return the reader to
		// after login. The Extended Access parameters live there and not in the
		// permalink, so dropping them leaves the flow unable to resume.
		const loginUrl = new URL(authenticationSettings.myAccountURL, window.location.origin);
		// 'redirect' param is used by newspack plugin's reader-activation to prepare auth callback URL.
		loginUrl.searchParams.set('redirect', window.location.href);
		// 'redirect_to' is what wp-login.php honours, on sites with no My Account page.
		loginUrl.searchParams.set('redirect_to', window.location.href);
		// Redirect to a login page for existing users to login.
		window.location = loginUrl.toString();
	}

	/**
	 * Login Existing User Promise callback handler.
	 */
	handleLoginPromise = new Promise(
		() => {
			GaaMetering.getLoginPromise().then(redirectToLogin);
		}
	);

	/**
	 * Register New User Promise callback handler.
	 */
	registerUserPromise = new Promise(
		(resolve) => {
			// Get the information for the user who has just registered.
			GaaMetering.getGaaUserPromise().then(
				(gaaUser) => {
					// Send that information to your Registration endpoint to register the user and
					// return the userState for the newly registered user.

					fetchFromRestAPI(
						'google/register',
						{
							method: 'POST',
							headers: { 'Content-type': 'text/plain' },
							body: gaaUser.credential
						}
					)
						.then(
							userState => {
								// This page was rendered for an anonymous visitor, so any grant
								// only shows on the next render. That includes SUBSCRIBER: a
								// Google-confirmed reader can satisfy a registration gate at once.
								if (userState.granted === true) {
									window.location.reload();
								}
								resolve(userState);
							}
						)
						.catch(
							error => {
								console.error(error);
								// The site refused this Google Account for an existing account. A
								// second Google click sends nothing, so the login page is the way on.
								if (error.status === 403) {
									redirectToLogin();
									return;
								}
								// Settle rather than hang: an unresolved promise leaves
								// GaaMetering waiting forever with the regwall on screen.
								resolve({ granted: false });
							}
						);
				}
			);
		}
	);

	/**
	 * Check whether publisher has provided access to the User or not.
	 */
	publisherEntitlementPromise = new Promise(
		(resolve) => {
			resolve({ granted: false });
		}
	);

	/**
	 * Check whether publisher has provided access to the User or not.
	 */
	getUserState = new Promise(
		(resolve) => {
			fetchFromRestAPI('login/status', { method: 'GET' })
				.then(
					userState => {
						resolve(userState);
					}
				)
				.catch(
					error => {
						console.error(error);
						// Treat an unreachable status endpoint as "no grant": the
						// paywall stays as the server rendered it.
						resolve({ granted: false });
					}
				);
		}
	);

	/**
	 * Fires when Google grants Extended Access — i.e. when the reader dismisses
	 * the Extended Access CTA. The grant is recorded server-side by hitting
	 * /unlock-article, which sets a per-(user, post) cookie that
	 * SinglePost_Subscription reads to lift the content gate.
	 */
	unlockArticle = () => {
		fetchFromRestAPI('unlock-article', { method: 'POST' })
			.then(jsonData => {
				// Reload only on a first-time grant, which is the one case where
				// the rendered page is now out of date. ALREADY_UNLOCKED and
				// SUBSCRIBER describe a page that is already showing the article,
				// so reloading on those would spin.
				if (jsonData.status === 'UNLOCKED') {
					window.location.reload();
				}
			})
			.catch(error => console.error(error));
	}

	/**
	 * Takes the reader to the paywall after they click Subscribe on the Extended
	 * Access CTA. Google closes the CTA, and Newspack's inline gate can sit well
	 * below the fold, so without this the click appears to do nothing. Focus
	 * moves with the scroll so keyboard and screen-reader users land there too.
	 *
	 * GaaMetering also calls this while the page loads, when Google declines
	 * Extended Access, and passes nothing that tells the two calls apart. That
	 * call must not move the reader past the article's opening. A click in
	 * Google's cross-origin frame activates this page without any input event
	 * reaching it, so the click is recognised as user activation with no recent
	 * input on the page itself. A browser without `navigator.userActivation`
	 * leaves the page alone.
	 *
	 * When the publisher set a subscription page, Subscribe takes the reader
	 * there instead. Google's Showcase review expects this. The page-load call
	 * never redirects, by the same activation check.
	 *
	 * An overlay gate is already on screen and is left alone, as is a page
	 * without Newspack's gate (WooCommerce Memberships' own notice, or no
	 * paywall). The article stays locked, and checkout is not opened directly:
	 * the gate may offer several products.
	 */
	showPaywall = () => {
		const activatedByGoogleFrame = navigator.userActivation
			&& navigator.userActivation.isActive
			&& performance.now() - lastPageInputAt > TRANSIENT_ACTIVATION_MS;
		if ( ! activatedByGoogleFrame ) {
			return;
		}
		if ( authenticationSettings.subscriptionURL ) {
			window.location.assign( authenticationSettings.subscriptionURL );
			return;
		}
		const gate = document.querySelector( '.newspack-content-gate__inline-gate' );
		if ( ! gate ) {
			return;
		}
		// A layout can hold controls it hides, which cannot take focus.
		const firstShown = ( selector ) => Array.from( gate.querySelectorAll( selector ) )
			.find( ( element ) => element.getClientRects().length > 0 );
		// On a registration form the reader's next step is typing an address, and
		// focusing its submit button invites an empty submission. The honeypot
		// field is also an email input, kept out of the tab order.
		const firstAction = firstShown( 'input[type="email"]:not([disabled]):not([tabindex="-1"])' )
			|| firstShown( 'a[href], button:not([disabled])' );
		// Centred rather than aligned to the top, so a sticky header can't cover it.
		// A visible scroll shows the reader where the paywall is in the article; a
		// reader who asked for reduced motion gets the jump instead.
		const reduceMotion = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		( firstAction || gate ).scrollIntoView( {
			block: 'center',
			behavior: reduceMotion ? 'auto' : 'smooth',
		} );
		if ( firstAction ) {
			firstAction.focus( { preventScroll: true } );
		}
	}

	/**
	 * Initialize GAA for Extended Access.
	 */
	GaaMetering.init(
		{
			googleApiClientId: authenticationSettings.googleClientApiID,
			userState: getUserState,
			allowedReferrers: allowedReferrers,
			handleLoginPromise: handleLoginPromise,
			registerUserPromise: registerUserPromise,
			publisherEntitlementPromise: getUserState,
			unlockArticle: unlockArticle,
			showPaywall: showPaywall,
		}
	);
}

// `swg-gaa.js` starts metering from its onload attribute when this script runs
// first. When `swg-gaa.js` runs first, that attribute finds nothing to call.
if ( window.GaaMetering ) {
	initGaaMetering();
}
