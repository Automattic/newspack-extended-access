<?php
/**
 * Registers required scripts for SwG implementation
 * specific to Newspack functionality.
 *
 * @package Newspack\ExtendedAccess
 */

namespace Newspack\ExtendedAccess;

use Newspack;

/**
 * Registers required scripts for SwG implementation
 * specific to Newspack functionality.
 */
class Google_ExtendedAccess {

	/**
	 * Google Extended Access URL parameter.
	 *
	 * @var string
	 */
	const GOOGLE_EA_REQUEST_PARAM = 'gaa_ts';

	/**
	 * Set up hooks and filters.
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'add_extended_access_ld_json' ), -1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_script' ) );
		add_action( 'query_vars', array( __CLASS__, 'add_extended_access_query_vars' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( __CLASS__, 'add_perfmatters_js_exclusions' ) );
		add_filter( 'perfmatters_defer_js_exclusions', array( __CLASS__, 'add_perfmatters_js_exclusions' ) );
	}

	/**
	 * Keeps Perfmatters from holding back the scripts behind the registration wall.
	 *
	 * With Delay JS set to `all`, the wall otherwise stays hidden until the
	 * reader's first interaction. Deferring `newspack-swg-js-extra` would run the
	 * settings after the script that reads them. Each entry is a script tag's `id`.
	 *
	 * @param string[] $exclusions The Perfmatters exclusions.
	 * @return string[] The exclusions with the Extended Access scripts added.
	 */
	public static function add_perfmatters_js_exclusions( $exclusions ) {
		return array_merge(
			(array) $exclusions,
			array( 'google-account-gsi-client', 'google-news-swg', 'google-news-swg-gaa', 'newspack-swg-js', 'newspack-swg-js-extra' )
		);
	}

	/**
	 * Check conditions for frontend markup insertion.
	 *
	 * Extended Access targets article pages, so both the LD+JSON schema
	 * (which declares `@type: Article`) and the SwG client libraries are
	 * scoped to single post views. Without this gate the schema would leak
	 * onto archives, pages, search, and CPT singulars where the `Article`
	 * type is incorrect and would confuse Google.
	 */
	private static function can_insert_frontend_markup() {
		/**
		 * Filters whether Extended Access markup is inserted on the current view.
		 *
		 * Publishers who gate a custom post type or a page need a way back in:
		 * without the schema Google's crawler reads the content as free and
		 * Extended Access stops being offered on it, with nothing in the admin
		 * to show that it stopped.
		 *
		 * @param bool $can_insert Whether to insert Extended Access frontend markup.
		 */
		return (bool) apply_filters( 'newspack_extended_access_can_insert_frontend_markup', is_singular( 'post' ) );
	}

	/**
	 * Embeds required LD+JSON schema for Google Extended Access.
	 */
	public static function add_extended_access_ld_json() {
		if ( ! self::can_insert_frontend_markup() ) {
			return;
		}

		// Whether the post is covered by content gating rules, from whichever
		// gating system is active. Stays null when no gating system can answer,
		// in which case no schema is emitted at all: a wrong answer here tells
		// Google that gated content is free.
		$is_post_restricted = null;
		if ( DependencyChecker::is_wc_memberships_loaded() ) {
			$is_post_restricted = wc_memberships_is_post_content_restricted();
		} elseif ( DependencyChecker::is_newspack_restriction_state_available() ) {
			$is_post_restricted = \Newspack\Content_Gate::post_has_restrictions( get_the_ID() );
		}

		if ( null !== $is_post_restricted ) {
			self::render_extended_access_ld_json( (bool) $is_post_restricted );
		}
	}

	/**
	 * Renders the LD+JSON schema for a known restriction state.
	 *
	 * Separate from the branching above so the schema's shape is exercised
	 * independently of which gating system supplied the state.
	 *
	 * @param bool $is_post_restricted Whether the post is covered by gating rules.
	 */
	public static function render_extended_access_ld_json( bool $is_post_restricted ) {
		// Add 'isAccessibleForFree' schema for compatibility with Google Extended Access.
		$flags = ( JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		$url_parts = wp_parse_url( home_url() );
		$domain    = str_replace( 'www.', '', $url_parts['host'] );

		$ld_json = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'Article',
			'isAccessibleForFree' => ! $is_post_restricted,
			'isPartOf'            => array(
				'@type'     => array( 'CreativeWork', 'Product' ),
				'name'      => get_bloginfo( 'name' ),
				'productID' => $domain . ':showcase',
			),
			'publisher'           => array(
				'@type' => 'Organization',
				'name'  => get_bloginfo( 'name' ),
			),
		);

		$ld_json = wp_json_encode( $ld_json, $flags );
		$ld_json = str_replace( "\n", PHP_EOL . "\t", $ld_json );
		?>
		<script type="application/ld+json" class="newspack-extended-access-schema">
			<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $ld_json;
			?>
		</script>
		<?php
	}

	/**
	 * Add query vars for Google Extended Access.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public static function add_extended_access_query_vars( $vars ) {
		$vars[] = self::GOOGLE_EA_REQUEST_PARAM;
		return $vars;
	}

	/**
	 * Gets the plugin's release version from its `Version` header.
	 *
	 * The header is the only version a release edits, so a script URL built on it
	 * changes with every release.
	 *
	 * @return string
	 */
	private static function get_plugin_version(): string {
		$plugin_data = get_file_data( dirname( __DIR__ ) . '/newspack-extended-access.php', array( 'Version' => 'Version' ) );
		return $plugin_data['Version'];
	}

	/**
	 * Enqueues scripts for Google Extended Access and Newspack SWG script.
	 */
	public static function enqueue_script() {
		if ( ! self::can_insert_frontend_markup() ) {
			return;
		}

		// Only enqueue scripts when Extended Access is happening.
		if ( empty( get_query_var( self::GOOGLE_EA_REQUEST_PARAM ) ) ) {
			return;
		}

		/*
		 * The reader reached this article through an Extended Access entry
		 * point. For readers who signed in rather than registering through
		 * Google, this is the only point at which the server sees that, and the
		 * unlock endpoint has nothing else to recognise them by.
		 */
		if ( is_user_logged_in() ) {
			REST_Controller::record_extended_access_entry( get_current_user_id() );
		}

		// Newspack Extended Access Script.
		$assets_path = plugins_url( '../assets/', __FILE__ );
		wp_register_script( 'newspack-swg', $assets_path . 'js/newspack-swg.js', array(), self::get_plugin_version(), array( 'strategy' => 'async' ) );
		wp_enqueue_script( 'newspack-swg' );

		$home_url_parts    = wp_parse_url( home_url() );
		$allowed_referrers = array( $home_url_parts['host'] );

		/*
		 * The page the SwG script sends existing readers to for logging in:
		 * WooCommerce's My Account when available, otherwise the WP login
		 * URL. Both are handed over bare - the script appends the return
		 * destination itself, from the live URL rather than the permalink,
		 * so the Extended Access query args needed to resume the flow after
		 * login survive the round trip.
		 */
		$my_account_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url();

		// Nonce for REST API.
		wp_localize_script(
			'newspack-swg',
			'authenticationSettings',
			array(
				'nonce'             => wp_create_nonce( 'wp_rest' ),
				'allowedReferrers'  => $allowed_referrers,
				'postID'            => get_the_ID(),
				'googleClientApiID' => get_option( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION, '' ),
				'myAccountURL'      => $my_account_url,
				// Built with `rest_url()` so the script works on installs served
				// from a subdirectory, a non-standard port, or with plain
				// permalinks (where REST lives under `?rest_route=`).
				'restURL'           => esc_url_raw( rest_url( REST_Controller::NAMESPACE . '/' ) ),
				'subscriptionURL'   => Admin_Settings::get_subscription_url(),
			)
		);

		// Google Extended Access Scripts.
		wp_print_script_tag(
			array(
				'id'    => 'google-account-gsi-client',
				'async' => true,
				'src'   => esc_url( 'https://accounts.google.com/gsi/client' ),
				'defer' => true,
			)
		);

		wp_print_script_tag(
			array(
				'id'                    => 'google-news-swg',
				'async'                 => true,
				'subscriptions-control' => 'manual',
				'src'                   => esc_url( 'https://news.google.com/swg/js/v1/swg.js' ),
			)
		);

		/*
		 * `newspack-swg.js` is async and optimization plugins change the order, so
		 * either script can run first. The one that runs second starts metering.
		 * The other half of this is at the end of newspack-swg.js.
		 */
		wp_print_script_tag(
			array(
				'id'     => 'google-news-swg-gaa',
				'defer'  => true,
				'src'    => esc_url( 'https://news.google.com/swg/js/v1/swg-gaa.js' ),
				'onload' => 'window.initGaaMetering && initGaaMetering()',
			)
		);
	}
}
