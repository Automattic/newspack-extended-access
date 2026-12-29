<?php
/**
 * Tests the Newspack Access Control (content gates) integration.
 *
 * @package Newspack\Tests
 */

use Newspack\ExtendedAccess\DependencyChecker;
use Newspack\ExtendedAccess\Google_ExtendedAccess;
use Newspack\ExtendedAccess\Initializer;
use Newspack\ExtendedAccess\REST_Controller;
use Newspack\ExtendedAccess\SinglePost_Subscription;

require_once dirname( __FILE__ ) . '/utils/class-plugin-manager.php';
require_once dirname( __FILE__ ) . '/utils/trait-hook-snapshot.php';
require_once dirname( __FILE__ ) . '/utils/class-newspack-ea-test-subscription-stub.php';
require_once dirname( __FILE__ ) . '/utils/wc-subscriptions-stubs.php';

/**
 * Tests that unlocks granted via Google Extended Access are honored by the
 * first-party Newspack Access Control gating (WooCommerce Memberships inactive).
 *
 * This class defines the NEWSPACK_CONTENT_GATES constant, which cannot be
 * undefined again, so it lives in its own phpunit testsuite ("Access Control
 * Integration") that is ordered last in phpunit.xml - and `composer test`
 * runs it as a separate phpunit process for full isolation. Any future test
 * that asserts flag-off behavior must not share a process with this suite.
 * (PHPUnit's run-class-in-separate-process mode is not usable here: the
 * re-executed WP tests bootstrap hangs on install.php against the parent's
 * open DB connections. Its annotation must also never be spelled with the
 * at-sign in this docblock - PHPUnit parses it from prose.)
 */
class Newspack_Test_Integration_Access_Control extends WP_UnitTestCase {

	use Newspack_Hook_Snapshot;

	/**
	 * The Newspack plugin release the suite is verified against. Pinned so the
	 * harness does not float with `releases/latest` (a moving target that can
	 * silently change what these tests exercise). Note Plugin_Manager::install
	 * skips the download when a newspack-plugin directory already exists in
	 * the test WP install, so a stale copy must be deleted for a new pin to
	 * take effect.
	 *
	 * @var string
	 */
	const NEWSPACK_PLUGIN_ZIP = 'https://github.com/Automattic/newspack-workspace/releases/download/newspack%406.56.4/newspack-plugin.zip';

	/**
	 * Sample post ID.
	 *
	 * @var int
	 */
	protected $post_id;

	/**
	 * Sample reader user ID.
	 *
	 * @var int
	 */
	protected $reader_id;

	/**
	 * Load the Newspack plugin, which provides the Access Control system.
	 */
	public static function set_up_before_class() {
		// Install and activate the Newspack plugin (no-ops when already present).
		\Newspack\ExtendedAccess\Plugin_Manager::install( self::NEWSPACK_PLUGIN_ZIP );
		\Newspack\ExtendedAccess\Plugin_Manager::activate( 'newspack-plugin' );

		// The plugin loaded after the bootstrap fired 'init'; fire it again so
		// init-dependent registrations (e.g. default access rules) run.
		do_action( 'init' );

		// The Newspack plugin's hooks were registered just now, so let the next
		// set_up() re-take the snapshot tear_down() restores from - otherwise
		// they are stripped after this class's first test whenever another test
		// class ran first. See the trait for the full mechanism.
		self::reset_hook_snapshot();

		// Enable the Access Control feature flag. Content_Gate re-reads the
		// constant on every call when IS_TEST_ENV is defined.
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Setup for the tests.
	 */
	public function set_up() {
		parent::set_up();

		SinglePost_Subscription::init();

		$this->post_id   = $this->factory->post->create();
		$this->reader_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * Remove unlock cookies and gates set by a test.
	 */
	public function tear_down() {
		// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		unset( $_COOKIE[ REST_Controller::get_unlock_cookie_name( $this->post_id, $this->reader_id ) ] );
		// phpcs:enable
		foreach ( \Newspack\Content_Gate::get_gates() as $gate ) {
			wp_delete_post( $gate['id'], true );
		}
		$GLOBALS['newspack_ea_test_subscriptions'] = array();
		$this->reset_post_gates_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Set the unlock cookie for a post/user pair.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID.
	 */
	private function set_unlock_cookie( $post_id, $user_id ) {
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$_COOKIE[ REST_Controller::get_unlock_cookie_name( $post_id, $user_id ) ] = '1';
	}

	/**
	 * Clear Content_Restriction_Control request-scoped caches, so gates
	 * created mid-test become visible to restriction checks.
	 */
	private function reset_post_gates_cache() {
		// Not all cache properties exist in every Newspack plugin release;
		// reset whichever this one has.
		foreach ( array( 'post_gates_map', 'post_gate_id_map', 'post_gate_layout_id_map' ) as $property_name ) {
			if ( ! property_exists( \Newspack\Content_Restriction_Control::class, $property_name ) ) {
				continue;
			}
			$cache_property = new ReflectionProperty( \Newspack\Content_Restriction_Control::class, $property_name );
			$cache_property->setAccessible( true );
			$cache_property->setValue( null, array() );
		}
	}

	/**
	 * Create a published gate applying to all posts.
	 *
	 * @param array $access_rules          The gate's custom access rules.
	 * @param int   $priority              The gate's priority; lower values are evaluated first.
	 * @param array $custom_access_changes Settings that replace the custom access defaults.
	 * @return int Gate ID.
	 */
	private function create_gate_with_access_rules( $access_rules, $priority = 1, $custom_access_changes = array() ) {
		$gate_id = \Newspack\Content_Gate::create_gate( array( 'title' => 'EA Paywall Gate' ) );
		\Newspack\Content_Gate::update_gate_settings(
			$gate_id,
			array(
				'title'         => 'EA Paywall Gate',
				'status'        => 'publish',
				'priority'      => $priority,
				'content_rules' => array(
					array(
						'slug'  => 'post_types',
						'value' => array( 'post' ),
					),
				),
				'registration'  => array(
					'active'               => false,
					'metering'             => array(
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					),
					'require_verification' => false,
					'gate_id'              => 0,
				),
				'custom_access' => array_merge(
					array(
						'active'       => true,
						'metering'     => array(
							'enabled' => false,
							'count'   => 0,
							'period'  => 'month',
						),
						'gate_id'      => 0,
						'access_rules' => $access_rules,
					),
					$custom_access_changes
				),
			)
		);
		$this->reset_post_gates_cache();
		return $gate_id;
	}

	/**
	 * Create a published paywall-style gate applying to all posts, which the
	 * test reader fails (email domain whitelist).
	 *
	 * @param array $layout_meta Optional meta to set on the gate layout post (e.g. overlay style).
	 * @return int Gate ID.
	 */
	private function create_failing_paywall_gate( $layout_meta = array() ) {
		$paywall_gate_id = $this->create_gate_with_access_rules(
			array(
				array(
					'slug'  => 'email_domain',
					'value' => 'vip.example.com',
				),
			)
		);
		if ( ! empty( $layout_meta ) ) {
			// Gate layouts are separate posts, auto-created by
			// update_gate_settings() and referenced from the settings meta;
			// apply layout meta (e.g. overlay style) to each of them, falling
			// back to the gate post itself for releases without layout posts.
			$layout_ids = array();
			foreach ( array( 'registration', 'custom_access' ) as $settings_key ) {
				$settings = get_post_meta( $paywall_gate_id, $settings_key, true );
				if ( is_array( $settings ) && ! empty( $settings['gate_layout_id'] ) ) {
					$layout_ids[] = (int) $settings['gate_layout_id'];
				}
			}
			if ( empty( $layout_ids ) ) {
				$layout_ids[] = $paywall_gate_id;
			}
			foreach ( array_unique( $layout_ids ) as $layout_id ) {
				foreach ( $layout_meta as $meta_key => $meta_value ) {
					update_post_meta( $layout_id, $meta_key, $meta_value );
				}
			}
		}
		$this->reset_post_gates_cache();
		return $paywall_gate_id;
	}

	/**
	 * Gives the test reader active subscriptions.
	 *
	 * @param array $start_by_product_id Start timestamps, keyed by the product each subscription is for.
	 */
	private function give_reader_subscriptions( $start_by_product_id ) {
		$GLOBALS['newspack_ea_test_subscriptions'] = array();
		foreach ( $start_by_product_id as $product_id => $start ) {
			$subscription_id = 9000 + $product_id;

			$GLOBALS['newspack_ea_test_subscriptions'][ $subscription_id ] = new Newspack_EA_Test_Subscription_Stub( $subscription_id, $start, array( $product_id ) );
		}
	}

	/**
	 * Sign in as the test reader, a verified reader account.
	 */
	private function act_as_verified_reader() {
		update_user_meta( $this->reader_id, \Newspack\Reader_Activation::READER, true );
		update_user_meta( $this->reader_id, \Newspack\Reader_Activation::EMAIL_VERIFIED, true );
		wp_set_current_user( $this->reader_id );
	}

	/**
	 * Requests the userState Google receives for the test reader on the test post.
	 *
	 * @return array The userState.
	 */
	private function get_reader_user_state() {
		$this->act_as_verified_reader();

		$status_request = new WP_REST_Request( 'GET', '/newspack-extended-access/v1/login/status' );
		$status_request->set_header( 'X-WP-Post-ID', (string) $this->post_id );
		return REST_Controller::api_verify_user( $status_request )->get_data();
	}

	/**
	 * A subscription rule on a gate, for one product.
	 *
	 * @param int $product_id Product ID.
	 * @return array The access rule.
	 */
	private function subscription_rule( $product_id ) {
		return array(
			'slug'  => 'subscription',
			'value' => array( $product_id ),
		);
	}

	/**
	 * The reported date is the start of the subscription that opens the gate.
	 * An older subscription to another product, such as a recurring donation,
	 * grants nothing here and must not be reported.
	 */
	public function test_subscription_timestamp_ignores_subscriptions_the_gate_does_not_accept() {
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 20 ) ) ) );
		$this->give_reader_subscriptions(
			array(
				10 => 1_500_000_000,
				20 => 1_600_000_000,
			)
		);

		$user_state = $this->get_reader_user_state();

		$this->assertSame( 'SUBSCRIBER', $user_state['grantReason'] );
		$this->assertSame( 1_600_000_000, $user_state['subscriptionTimestamp'] );
	}

	/**
	 * When several subscriptions open the gate, the reader became a subscriber
	 * at the earliest one.
	 */
	public function test_subscription_timestamp_is_the_earliest_granting_subscription() {
		$this->create_gate_with_access_rules(
			array(
				array( $this->subscription_rule( 20 ) ),
				array( $this->subscription_rule( 30 ) ),
			)
		);
		$this->give_reader_subscriptions(
			array(
				20 => 1_700_000_000,
				30 => 1_600_000_000,
			)
		);

		$this->assertSame( 1_600_000_000, $this->get_reader_user_state()['subscriptionTimestamp'] );
	}

	/**
	 * Gates are evaluated in priority order and the first one the reader passes
	 * decides access, so the subscriptions accepted by later gates grant nothing.
	 */
	public function test_subscription_timestamp_comes_from_the_gate_that_decides_access() {
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 10 ) ) ), 2 );
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 20 ) ) ), 1 );
		$this->give_reader_subscriptions(
			array(
				10 => 1_500_000_000,
				20 => 1_600_000_000,
			)
		);

		$this->assertSame( 1_600_000_000, $this->get_reader_user_state()['subscriptionTimestamp'] );
	}

	/**
	 * A rule group the reader fails grants nothing, even when one of its rules
	 * is a subscription the reader holds. Without a granting subscription the
	 * registration date stands in, because SUBSCRIBER requires a timestamp.
	 *
	 * @dataProvider provide_access_without_a_granting_subscription
	 *
	 * @param bool $has_gate Whether a gate applies to the post.
	 */
	public function test_subscription_timestamp_falls_back_without_a_granting_subscription( $has_gate ) {
		if ( $has_gate ) {
			$this->create_gate_with_access_rules(
				array(
					array(
						$this->subscription_rule( 10 ),
						array(
							'slug'  => 'email_domain',
							'value' => 'vip.example.com',
						),
					),
					array(
						array(
							'slug'  => 'email_domain',
							'value' => substr( strrchr( get_userdata( $this->reader_id )->user_email, '@' ), 1 ),
						),
					),
				)
			);
		}
		$this->give_reader_subscriptions( array( 10 => 1_500_000_000 ) );

		$user_state = $this->get_reader_user_state();

		$this->assertSame( 'SUBSCRIBER', $user_state['grantReason'] );
		$this->assertSame( $user_state['registrationTimestamp'], $user_state['subscriptionTimestamp'] );
	}

	/**
	 * Cases of a reader with access that no subscription granted.
	 *
	 * @return array
	 */
	public function provide_access_without_a_granting_subscription() {
		return array(
			'gate opened by another rule' => array( true ),
			'post with no gate'           => array( false ),
		);
	}

	/**
	 * A gate that switches off access during payment recovery does not count a
	 * subscription in recovery, so the date comes from the active one.
	 */
	public function test_subscription_timestamp_follows_the_gate_payment_recovery_setting() {
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 20 ) ) ), 1, array( 'payment_recovery_grace' => false ) );
		$GLOBALS['newspack_ea_test_subscriptions'] = array(
			9001 => new Newspack_EA_Test_Subscription_Stub( 9001, 1_500_000_000, array( 20 ), 'on-hold', time() + DAY_IN_SECONDS ),
			9002 => new Newspack_EA_Test_Subscription_Stub( 9002, 1_600_000_000, array( 20 ) ),
		);

		$this->assertSame( 1_600_000_000, $this->get_reader_user_state()['subscriptionTimestamp'] );
	}

	/**
	 * Rules kept on a gate with custom access switched off grant nothing, so a
	 * subscription they name is not what let the reader through.
	 */
	public function test_subscription_timestamp_ignores_rules_on_inactive_custom_access() {
		$gate_id = $this->create_gate_with_access_rules( array( array( $this->subscription_rule( 20 ) ) ), 1, array( 'active' => false ) );
		\Newspack\Content_Gate::update_registration_settings( $gate_id, array( 'active' => true ) );
		$this->reset_post_gates_cache();
		$this->give_reader_subscriptions( array( 20 => 1_600_000_000 ) );

		$user_state = $this->get_reader_user_state();

		$this->assertSame( 'SUBSCRIBER', $user_state['grantReason'] );
		$this->assertSame( $user_state['registrationTimestamp'], $user_state['subscriptionTimestamp'] );
	}

	/**
	 * A gate that refuses the reader and has a layout to show ends the walk, as
	 * it does in Access Control. On an exempt post the reader still has access,
	 * and a subscription accepted further down the list did not grant it.
	 */
	public function test_subscription_timestamp_stops_at_a_refusing_gate_with_a_layout() {
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 10 ) ) ), 1 );
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 20 ) ) ), 2 );
		update_post_meta( $this->post_id, \Newspack\Content_Restriction_Control::IS_EXEMPT_META_KEY, true );
		$this->give_reader_subscriptions( array( 20 => 1_600_000_000 ) );

		$user_state = $this->get_reader_user_state();

		$this->assertSame( 'SUBSCRIBER', $user_state['grantReason'] );
		$this->assertSame( $user_state['registrationTimestamp'], $user_state['subscriptionTimestamp'] );
	}

	/**
	 * A gate that refuses the reader with no layout to show is passed over, so
	 * the next gate decides.
	 */
	public function test_subscription_timestamp_skips_a_refusing_gate_with_no_layout() {
		$refusing_gate_id = $this->create_gate_with_access_rules( array( array( $this->subscription_rule( 10 ) ) ), 1 );
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 20 ) ) ), 2 );
		$custom_access                   = get_post_meta( $refusing_gate_id, 'custom_access', true );
		$custom_access['gate_layout_id'] = 0;
		update_post_meta( $refusing_gate_id, 'custom_access', $custom_access );
		$this->reset_post_gates_cache();
		$this->give_reader_subscriptions( array( 20 => 1_600_000_000 ) );

		$this->assertSame( 1_600_000_000, $this->get_reader_user_state()['subscriptionTimestamp'] );
	}

	/**
	 * Google discards the whole userState when `subscriptionTimestamp` is in
	 * the future, which would turn a subscriber into an anonymous visitor.
	 */
	public function test_subscription_timestamp_skips_a_future_start_date() {
		$this->create_gate_with_access_rules( array( array( $this->subscription_rule( 20 ) ) ) );
		$this->give_reader_subscriptions( array( 20 => time() + DAY_IN_SECONDS ) );

		$user_state = $this->get_reader_user_state();

		$this->assertSame( $user_state['registrationTimestamp'], $user_state['subscriptionTimestamp'] );
	}

	/**
	 * Create a paywall gate that gives signed-in readers free articles per month.
	 *
	 * @param int $free_articles Monthly allowance.
	 * @return int Gate ID.
	 */
	private function create_metered_paywall_gate( $free_articles ) {
		return $this->create_gate_with_access_rules(
			array(
				array(
					'slug'  => 'email_domain',
					'value' => 'vip.example.com',
				),
			),
			1,
			array(
				'metering' => array(
					'enabled' => true,
					'count'   => $free_articles,
					'period'  => 'month',
				),
			)
		);
	}

	/**
	 * Open a post as the test reader, the way the article page does before the
	 * page asks for the userState. Opening a restricted post spends a metered
	 * view when the reader has one left.
	 *
	 * @param int $post_id Post ID.
	 * @return bool Whether the reader can read the post.
	 */
	private function open_post_as_reader( $post_id ) {
		$this->act_as_verified_reader();
		$this->go_to( get_permalink( $post_id ) );
		// Access Control applies the meter after the gate decides, as it does when rendering the article.
		$is_restricted = \Newspack\Content_Gate::is_post_restricted( $post_id ) && apply_filters( 'newspack_content_gate_restrict_post', true, $post_id );
		// The userState request is a separate REST request, outside the article's query.
		$this->go_to( home_url( '/' ) );
		$this->reset_post_gates_cache();
		$this->reset_metering_cache();
		return ! $is_restricted;
	}

	/**
	 * Clear the Metering request cache, so each simulated request reads the meter afresh.
	 */
	private function reset_metering_cache() {
		$cache_property = new ReflectionProperty( \Newspack\Metering::class, 'logged_in_metering_cache' );
		$cache_property->setAccessible( true );
		$cache_property->setValue( null, array() );
	}

	/**
	 * The reader's metered views this period, as Newspack stores them.
	 *
	 * @param int $gate_id Gate ID.
	 * @return int[] Post IDs.
	 */
	private function get_reader_metered_post_ids( $gate_id ) {
		$meter_data = get_user_meta( $this->reader_id, \Newspack\Metering::METERING_META_KEY . '_' . \Newspack\Metering::get_meter_key( $gate_id, true ), true );
		return is_array( $meter_data ) ? array_map( 'intval', $meter_data['content'] ?? array() ) : array();
	}

	/**
	 * A reader the Newspack meter lets through has access the publisher grants.
	 * Reporting it to Google keeps Google from offering its Extended Access
	 * prompt on an article the reader can already read. The reader stays
	 * identified, because METERING still describes a registered reader.
	 */
	public function test_user_state_reports_the_newspack_meter_as_metering() {
		$this->create_metered_paywall_gate( 5 );
		$this->assertTrue( $this->open_post_as_reader( $this->post_id ), 'The meter should let the reader read the article.' );

		$user_state = $this->get_reader_user_state();

		$this->assertTrue( $user_state['granted'] );
		$this->assertSame( 'METERING', $user_state['grantReason'] );
		$this->assertArrayHasKey( 'id', $user_state );
		$this->assertSame( strtotime( get_userdata( $this->reader_id )->user_registered ), $user_state['registrationTimestamp'] );
	}

	/**
	 * A site can turn metering off, or veto metered access, through Newspack's
	 * filters after the view is recorded. The article then stays locked, so
	 * Google must not hear of a grant.
	 *
	 * @dataProvider provide_filters_that_lock_a_metered_article
	 *
	 * @param string $filter_name Newspack filter the site hooks.
	 * @param string $callback    Callback that locks the article.
	 */
	public function test_user_state_has_no_grant_when_the_site_overrides_the_meter( $filter_name, $callback ) {
		$this->create_metered_paywall_gate( 5 );
		$this->assertTrue( $this->open_post_as_reader( $this->post_id ), 'The meter should record the view first.' );
		add_filter( $filter_name, $callback );

		$user_state = $this->get_reader_user_state();

		remove_filter( $filter_name, $callback );
		$this->assertFalse( $user_state['granted'] );
	}

	/**
	 * Newspack filters a site can use to lock an article the meter recorded.
	 *
	 * @return array
	 */
	public function provide_filters_that_lock_a_metered_article() {
		return array(
			'metering vetoed'       => array( 'newspack_content_gate_is_logged_in_metering_allowed', '__return_false' ),
			'metering switched off' => array( 'newspack_content_gate_metering_short_circuit', '__return_true' ),
		);
	}

	/**
	 * Asking for the userState never spends a metered view: the article page
	 * already spent it, or the reader cannot read the article.
	 */
	public function test_user_state_does_not_spend_a_metered_view() {
		$gate_id = $this->create_metered_paywall_gate( 5 );
		// Inside the article's query Newspack can find the gate, so a check
		// that spends a view would record one here.
		$this->go_to( get_permalink( $this->post_id ) );

		$user_state = $this->get_reader_user_state();

		$this->assertFalse( $user_state['granted'] );
		$this->assertSame( array(), $this->get_reader_metered_post_ids( $gate_id ) );
	}

	/**
	 * Once the meter is spent the reader has no access, and Google gets a
	 * registered reader without a grant, so it can offer Extended Access.
	 */
	public function test_user_state_has_no_grant_once_the_newspack_meter_is_spent() {
		$this->create_metered_paywall_gate( 1 );
		$this->assertTrue( $this->open_post_as_reader( $this->factory->post->create() ), 'The first article should use the only metered view.' );
		$this->assertFalse( $this->open_post_as_reader( $this->post_id ), 'The spent meter should keep the article locked.' );

		$user_state = $this->get_reader_user_state();

		$this->assertFalse( $user_state['granted'] );
		$this->assertArrayNotHasKey( 'grantReason', $user_state );
		$this->assertArrayHasKey( 'id', $user_state );
	}

	/**
	 * Without WooCommerce Memberships active, the legacy restriction handler
	 * must be a no-op instead of a fatal.
	 */
	public function test_no_fatal_without_woocommerce_memberships() {
		$this->assertFalse( DependencyChecker::is_wc_memberships_loaded(), 'Precondition: WCM is not loaded in this suite.' );

		SinglePost_Subscription::manage_paywall_restriction();

		// The handler's whole job under Access Control is to do nothing, so the
		// observable outcome is that it removed no Woo Memberships hook and
		// reaching this line at all means it did not fatal.
		$this->assertFalse(
			has_action( 'the_content', 'wc_memberships_the_content' ),
			'No Woo Memberships content handler may be left registered when WCM is inactive.'
		);
	}

	/**
	 * A logged-in reader with a valid unlock cookie is not restricted: the
	 * restriction predicate itself is lifted, which opens every Access Control
	 * surface that keys off it (inline gate, overlay gate, prompt suppression,
	 * article_view activity suppression).
	 */
	public function test_unlock_cookie_lifts_restriction_predicate() {
		wp_set_current_user( $this->reader_id );
		$this->set_unlock_cookie( $this->post_id, $this->reader_id );
		$this->assertFalse(
			apply_filters( 'newspack_is_post_restricted', true, $this->post_id ),
			'A valid unlock cookie must lift the restriction predicate.'
		);
	}

	/**
	 * Without an unlock cookie the post stays restricted.
	 */
	public function test_no_cookie_stays_restricted() {
		wp_set_current_user( $this->reader_id );
		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', true, $this->post_id ),
			'Without an unlock cookie the restriction must hold.'
		);
	}

	/**
	 * An unlock cookie for a different post does not unlock this post.
	 */
	public function test_cookie_for_other_post_stays_restricted() {
		wp_set_current_user( $this->reader_id );
		$other_post_id = $this->factory->post->create();
		$this->set_unlock_cookie( $other_post_id, $this->reader_id );
		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', true, $this->post_id ),
			'An unlock for another post must not unlock this post.'
		);
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		unset( $_COOKIE[ REST_Controller::get_unlock_cookie_name( $other_post_id, $this->reader_id ) ] );
	}

	/**
	 * An unlock cookie minted for a different user does not unlock the post
	 * for the current user.
	 */
	public function test_cookie_for_other_user_stays_restricted() {
		$other_reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->reader_id );

		$this->set_unlock_cookie( $this->post_id, $other_reader_id );

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', true, $this->post_id ),
			'An unlock minted for another user must not unlock the post.'
		);
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		unset( $_COOKIE[ REST_Controller::get_unlock_cookie_name( $this->post_id, $other_reader_id ) ] );
	}

	/**
	 * Anonymous visitors never get an unlock, even if a cookie is present.
	 */
	public function test_anonymous_with_cookie_stays_restricted() {
		wp_set_current_user( 0 );
		$this->set_unlock_cookie( $this->post_id, 0 );
		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', true, $this->post_id ),
			'Anonymous visitors must stay restricted.'
		);
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		unset( $_COOKIE[ REST_Controller::get_unlock_cookie_name( $this->post_id, 0 ) ] );
	}

	/**
	 * The overlay gate must not render over an unlocked post: it is an
	 * independent rendering path from the inline gate, keying off the
	 * restriction predicate.
	 */
	public function test_overlay_gate_not_rendered_for_unlocked_post() {
		$this->create_failing_paywall_gate( array( 'style' => 'overlay' ) );
		wp_set_current_user( $this->reader_id );
		$this->go_to( get_permalink( $this->post_id ) );

		// With an unlock: predicate lifted, overlay must not render.
		$this->set_unlock_cookie( $this->post_id, $this->reader_id );
		$this->assertFalse( \Newspack\Content_Gate::is_post_restricted( $this->post_id ), 'Precondition: the unlock lifts the restriction.' );
		ob_start();
		\Newspack\Content_Gate::render_overlay_gate();
		$overlay_output_unlocked = ob_get_clean();
		$this->assertStringNotContainsString(
			'newspack-content-gate__overlay-gate',
			$overlay_output_unlocked,
			'The overlay gate must not render over an unlocked post.'
		);

		// Without the unlock: reader is restricted and the overlay renders.
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		unset( $_COOKIE[ REST_Controller::get_unlock_cookie_name( $this->post_id, $this->reader_id ) ] );
		$this->assertTrue( \Newspack\Content_Gate::is_post_restricted( $this->post_id ), 'Precondition: the reader fails the paywall rule.' );
		ob_start();
		\Newspack\Content_Gate::render_overlay_gate();
		$overlay_output_locked = ob_get_clean();
		$this->assertStringContainsString(
			'newspack-content-gate__overlay-gate',
			$overlay_output_locked,
			'The overlay gate renders for a locked reader (control).'
		);
	}

	/**
	 * Campaigns prompts are not suppressed and the article_view reader
	 * activity is not dropped on an unlocked view.
	 */
	public function test_popups_and_article_view_not_suppressed_for_unlocked_post() {
		$this->create_failing_paywall_gate();
		wp_set_current_user( $this->reader_id );
		$this->go_to( get_permalink( $this->post_id ) );
		$article_view_activity = array( 'action' => 'article_view' );

		// Control: on a locked view both surfaces suppress.
		\Newspack\Content_Gate::is_post_restricted( $this->post_id ); // Warm the gate map, as restrict_post() does on a real request.
		$this->assertTrue(
			apply_filters( 'newspack_popups_assess_has_disabled_popups', false ),
			'Prompts are suppressed on a locked view (control).'
		);
		$this->assertFalse(
			apply_filters( 'newspack_reader_activity_article_view', $article_view_activity ),
			'The article_view activity is dropped on a locked view (control).'
		);

		// With the unlock: neither surface suppresses.
		$this->set_unlock_cookie( $this->post_id, $this->reader_id );
		$this->assertFalse(
			apply_filters( 'newspack_popups_assess_has_disabled_popups', false ),
			'Prompts must not be suppressed on an unlocked view.'
		);
		$this->assertSame(
			$article_view_activity,
			apply_filters( 'newspack_reader_activity_article_view', $article_view_activity ),
			'The article_view activity must not be dropped on an unlocked view.'
		);
	}

	/**
	 * An unlocked view must not consume a metered view: the metering
	 * short-circuit fires for the unlocked post.
	 */
	public function test_metering_short_circuit_with_unlock() {
		wp_set_current_user( $this->reader_id );
		$this->set_unlock_cookie( $this->post_id, $this->reader_id );
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assertTrue(
			apply_filters( 'newspack_content_gate_metering_short_circuit', null ),
			'Metering must be short-circuited for an unlocked view.'
		);
	}

	/**
	 * Metering proceeds normally when there is no unlock.
	 */
	public function test_metering_not_short_circuited_without_unlock() {
		wp_set_current_user( $this->reader_id );
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assertNull(
			apply_filters( 'newspack_content_gate_metering_short_circuit', null ),
			'Metering must not be short-circuited without an unlock.'
		);
	}

	/**
	 * A gated post is not restricted inside a feed, so Google News can ingest
	 * the full article. Without this, Access Control's restrict_feeds setting -
	 * which is on by default - truncates the body to the gate excerpt and the
	 * article stops being eligible for Extended Access entirely.
	 */
	public function test_gated_post_is_unrestricted_in_feeds() {
		wp_set_current_user( 0 );

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', true, $this->post_id ),
			'Outside a feed the gated post stays restricted.'
		);

		global $wp_query;
		$was_feed          = $wp_query->is_feed;
		$wp_query->is_feed = true;
		$restricted_in_feed = apply_filters( 'newspack_is_post_restricted', true, $this->post_id );
		$wp_query->is_feed = $was_feed;

		$this->assertFalse(
			$restricted_in_feed,
			'A gated post must not be restricted inside a feed, or Google News cannot ingest it.'
		);
	}

	/**
	 * Extended Access overrides both feed restriction settings, so each settings
	 * screen gets a reason to show its control as disabled.
	 *
	 * @dataProvider provide_feed_setting_lock_filters
	 *
	 * @param string $lock_filter Filter the settings screen reads.
	 */
	public function test_feed_settings_are_declared_overridden( $lock_filter ) {
		$this->assertStringContainsString( 'Newspack Extended Access', apply_filters( $lock_filter, false ) );
	}

	/**
	 * A reason another integration gave for one feed is more specific than the
	 * general one, and can contradict it: that feed may need a password.
	 */
	public function test_feed_setting_keeps_a_reason_already_given() {
		$this->assertSame( 'The app controls this feed.', apply_filters( 'newspack_rss_feed_restriction_locked', 'The app controls this feed.' ) );
	}

	/**
	 * The filters behind the two feed restriction controls.
	 *
	 * @return array[]
	 */
	public function provide_feed_setting_lock_filters() {
		return array(
			'site-wide setting'       => array( 'newspack_content_gate_feed_restriction_locked' ),
			'setting on one RSS feed' => array( 'newspack_rss_feed_restriction_locked' ),
		);
	}

	/**
	 * The unlock-article endpoint reports a metered unlock as an unlock, not as
	 * SUBSCRIBER: holding an unlock cookie is not full gate access. The reader
	 * here already holds one, so the endpoint answers ALREADY_UNLOCKED — the
	 * repeat-call form of the same state.
	 */
	public function test_unlock_article_reports_unlocked_not_subscriber() {
		$this->create_failing_paywall_gate();
		wp_set_current_user( $this->reader_id );
		$this->set_unlock_cookie( $this->post_id, $this->reader_id );

		$unlock_request = new WP_REST_Request( 'POST', '/newspack-extended-access/v1/unlock-article' );
		$unlock_request->set_header( 'X-WP-Post-ID', (string) $this->post_id );
		$unlock_response = REST_Controller::api_unlock_article( $unlock_request );

		$this->assertSame(
			'ALREADY_UNLOCKED',
			$unlock_response->get_data()['status'],
			'A reader whose only access is the unlock must be reported as unlocked, not as SUBSCRIBER.'
		);
		// The gate evaluation above detaches the unlock filter to avoid reading a
		// metered unlock as full access. Leaving it detached would silently stop
		// lifting restrictions for the rest of the request, and set_up() re-runs
		// init() for every test, so nothing else here would notice.
		$this->assertNotFalse(
			has_filter( 'newspack_is_post_restricted', [ SinglePost_Subscription::class, 'maybe_unrestrict_unlocked_post' ] ),
			'The unlock filter must be restored after the gate access check.'
		);
	}

	/**
	 * The unlock-article endpoint reports SUBSCRIBER for a reader with actual
	 * gate access (no gates restrict them).
	 */
	public function test_unlock_article_reports_subscriber_with_gate_access() {
		// No gates: the reader has full access to the post.
		wp_set_current_user( $this->reader_id );

		$unlock_request = new WP_REST_Request( 'POST', '/newspack-extended-access/v1/unlock-article' );
		$unlock_request->set_header( 'X-WP-Post-ID', (string) $this->post_id );
		$unlock_response = REST_Controller::api_unlock_article( $unlock_request );

		$this->assertSame(
			'SUBSCRIBER',
			$unlock_response->get_data()['status'],
			'A reader with full access must be reported as SUBSCRIBER.'
		);
	}

	/**
	 * Access Control is detected as an available gating system.
	 */
	public function test_access_control_detected() {
		$this->assertTrue(
			DependencyChecker::is_newspack_access_control_active(),
			'Access Control must be detected when Newspack is active and the feature flag is on.'
		);
	}

	/**
	 * On a site with Access Control (and no WCM), dependencies are valid as
	 * long as the Google Client API ID is configured.
	 */
	public function test_dependencies_valid_with_access_control_only() {
		update_option( 'newspack_extended_access__google_client_api_id', 'example.com' );
		$this->assertTrue(
			Initializer::has_valid_dependencies(),
			'EA must consider dependencies valid on an Access Control site without WCM.'
		);
		delete_option( 'newspack_extended_access__google_client_api_id' );
	}

	/**
	 * Without a Google Client API ID, dependencies are invalid even with
	 * Access Control present.
	 */
	public function test_dependencies_invalid_without_google_client_id() {
		delete_option( 'newspack_extended_access__google_client_api_id' );
		$this->assertFalse(
			Initializer::has_valid_dependencies(),
			'The Google Client API ID requirement still applies under Access Control.'
		);
	}

	/**
	 * On an Access Control site (WCM inactive) with no client ID configured,
	 * the admin notice links to the standalone settings page - the reachable
	 * surface - rather than the unreachable wc-settings Memberships tab.
	 */
	public function test_missing_client_id_notice_links_to_settings_page() {
		delete_option( 'newspack_extended_access__google_client_api_id' );

		ob_start();
		Initializer::show_admin_notice__error();
		$notice_html = ob_get_clean();

		$this->assertStringContainsString(
			'options-general.php?page=' . \Newspack\ExtendedAccess\Admin_Settings::PAGE_SLUG,
			$notice_html,
			'The missing-client-ID notice must link to the standalone settings page.'
		);
		$this->assertStringNotContainsString(
			'wc-settings',
			$notice_html,
			'The notice must not point at the WooCommerce settings tab when WCM is inactive.'
		);
	}

	/**
	 * The missing-client-ID notice is suppressed on the settings page itself,
	 * where it would only point back at the page the admin is already on.
	 */
	public function test_missing_client_id_notice_suppressed_on_settings_page() {
		delete_option( 'newspack_extended_access__google_client_api_id' );

		set_current_screen( 'settings_page_' . \Newspack\ExtendedAccess\Admin_Settings::PAGE_SLUG );
		ob_start();
		Initializer::show_admin_notice__error();
		$notice_html = ob_get_clean();
		set_current_screen( 'front' );

		$this->assertSame( '', $notice_html, 'No notice must render on the Extended Access settings page itself.' );
	}

	/**
	 * The LD+JSON schema reports a gated post as not accessible for free.
	 */
	public function test_ld_json_marks_gated_post_as_not_free() {
		$this->go_to( get_permalink( $this->post_id ) );

		ob_start();
		Google_ExtendedAccess::render_extended_access_ld_json( true );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'newspack-extended-access-schema', $output, 'The LD+JSON schema must be emitted.' );
		$this->assertStringContainsString( '"isAccessibleForFree":false', $output, 'A gated post must be marked not accessible for free.' );
	}

	/**
	 * The LD+JSON schema marks ungated posts as accessible for free.
	 */
	public function test_ld_json_marks_ungated_post_as_free() {
		$this->go_to( get_permalink( $this->post_id ) );

		ob_start();
		Google_ExtendedAccess::render_extended_access_ld_json( false );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'newspack-extended-access-schema', $output, 'The LD+JSON schema must be emitted.' );
		$this->assertStringContainsString( '"isAccessibleForFree":true', $output, 'An ungated post must be marked accessible for free.' );
	}

	/**
	 * The restriction state becomes knowable as soon as the Access Control
	 * implementation registers on the filter.
	 */
	public function test_restriction_state_available_once_access_control_implements_the_filter() {
		$this->assertTrue(
			DependencyChecker::is_newspack_restriction_state_available(),
			'The restriction state is knowable once the Access Control implementation is registered.'
		);

		remove_filter( 'newspack_post_has_restrictions', DependencyChecker::NEWSPACK_POST_HAS_RESTRICTIONS_CALLBACK );

		$this->assertFalse(
			DependencyChecker::is_newspack_restriction_state_available(),
			'The restriction state stops being knowable when the implementation goes away.'
		);
	}

	/**
	 * The callback name is a cross-repo contract: if the Newspack plugin ever
	 * renames or relocates its implementation, this plugin goes permanently
	 * quiet with no other symptom, so assert the constant against the real class.
	 */
	public function test_restriction_callback_constant_matches_the_newspack_implementation() {
		$this->assertTrue(
			is_callable( DependencyChecker::NEWSPACK_POST_HAS_RESTRICTIONS_CALLBACK ),
			'The pinned callback must name a real, callable Newspack implementation.'
		);
		$this->assertNotFalse(
			has_filter( 'newspack_post_has_restrictions', DependencyChecker::NEWSPACK_POST_HAS_RESTRICTIONS_CALLBACK ),
			'The Newspack implementation must be registered under the exact callback identity this plugin looks for.'
		);
	}

	/**
	 * `Content_Gate::post_has_restrictions()` returns a filtered default of
	 * false, so a Newspack build that does not yet answer
	 * `newspack_post_has_restrictions` for content gates reports every post as
	 * ungated. Emitting the schema off that default would tell Google that
	 * gated articles are free, so no schema is emitted until the Access
	 * Control implementation is present. This decouples the plugin's release
	 * from the Newspack plugin's: EA may be deployed to an Access Control site
	 * ahead of the implementation without mislabeling gated content.
	 *
	 * The pinned Newspack release carries the implementation, so removing its
	 * callback recreates the state of a release that predates it.
	 */
	public function test_ld_json_skipped_when_restriction_state_is_unknowable() {
		$this->go_to( get_permalink( $this->post_id ) );
		remove_filter( 'newspack_post_has_restrictions', DependencyChecker::NEWSPACK_POST_HAS_RESTRICTIONS_CALLBACK );

		$this->assertNotFalse(
			has_filter( 'newspack_post_has_restrictions' ),
			'Guards the reason the check is by name: Woo Memberships registers on this filter even with Memberships inactive, so a bare has_filter() would wrongly report the state as knowable.'
		);
		$this->assertFalse(
			DependencyChecker::is_newspack_restriction_state_available(),
			'The restriction state is not knowable without the Access Control implementation of the filter.'
		);

		ob_start();
		Google_ExtendedAccess::add_extended_access_ld_json();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'newspack-extended-access-schema', $output, 'No schema may be emitted when the restriction state is unknowable.' );
	}

}
