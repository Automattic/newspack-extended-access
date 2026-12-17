<?php
/**
 * Tests the standalone wp-admin settings page.
 *
 * @package Newspack\Tests
 */

use Newspack\ExtendedAccess\Admin_Settings;

/**
 * Tests the Admin_Settings surface: menu registration, option sanitization,
 * and field rendering. This surface must work without WooCommerce
 * Memberships, so no WCM stack is loaded here.
 */
class Newspack_Test_Admin_Settings extends WP_UnitTestCase {

	/**
	 * Setup for the tests.
	 */
	public function set_up() {
		parent::set_up();
		// The settings-error API lives in an admin-only include.
		require_once ABSPATH . 'wp-admin/includes/template.php';
		// Settings errors accumulate in a global that persists across tests.
		$GLOBALS['wp_settings_errors'] = array();
		// So does the admin menu, so a page registered by one test would still
		// be found by the next one and mask a failed registration.
		$GLOBALS['menu']              = array();
		$GLOBALS['submenu']           = array();
		$GLOBALS['_registered_pages'] = array();
		$GLOBALS['_parent_pages']     = array();
		delete_option( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION );
		delete_option( Admin_Settings::SUBSCRIPTION_URL_OPTION );
	}

	/**
	 * The settings page is registered under the Settings menu for admins.
	 */
	public function test_settings_page_registered_for_admins() {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		Admin_Settings::register_settings_page();

		$settings_page_url = menu_page_url( Admin_Settings::PAGE_SLUG, false );
		$this->assertStringContainsString(
			'options-general.php?page=' . Admin_Settings::PAGE_SLUG,
			$settings_page_url,
			'The settings page must be registered as a Settings submenu page.'
		);
		$this->assertSame(
			Admin_Settings::get_settings_url(),
			$settings_page_url,
			'The URL the admin notice links to must be the registered page URL.'
		);
	}

	/**
	 * The page holds a credential for an authentication flow, so the capability
	 * bar is part of its contract rather than an implementation detail. Locking
	 * it down here means a later refactor that widens the capability, or drops
	 * the guard in the render callback as "redundant with add_options_page",
	 * cannot keep the suite green.
	 */
	public function test_settings_page_not_registered_for_non_admins() {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		Admin_Settings::register_settings_page();

		$this->assertEmpty(
			menu_page_url( Admin_Settings::PAGE_SLUG, false ),
			'A reader-level user must not get the Extended Access settings page in their menu.'
		);
	}

	/**
	 * Rendering is guarded independently of the menu registration, so reaching
	 * the page URL directly is refused rather than served.
	 */
	public function test_render_settings_page_refuses_non_admins() {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$this->expectException( 'WPDieException' );

		Admin_Settings::render_settings_page();
	}

	/**
	 * Saving the option runs the sanitize callback registered via
	 * register_setting: markup is stripped and whitespace trimmed.
	 */
	public function test_option_save_is_sanitized() {
		Admin_Settings::register_settings();

		update_option( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION, "  <b>1234-abc.apps.googleusercontent.com</b>\n" );

		$this->assertSame(
			'1234-abc.apps.googleusercontent.com',
			get_option( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION ),
			'The stored client ID must be stripped of markup and surrounding whitespace.'
		);
	}

	/**
	 * An invalid-looking client ID is still saved (matching the WooCommerce
	 * surface) but surfaces a settings-error warning.
	 */
	public function test_invalid_client_id_saves_with_warning() {
		$sanitized_value = Admin_Settings::sanitize_google_client_api_id( 'not a hostname' );

		$this->assertSame( 'not a hostname', $sanitized_value, 'An invalid value must still be saved.' );

		$settings_errors = get_settings_errors( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION );
		$this->assertCount( 1, $settings_errors, 'An invalid value must surface exactly one settings error.' );
		$this->assertSame( 'warning', $settings_errors[0]['type'], 'The settings error must be a warning, not a hard failure.' );
	}

	/**
	 * A first-ever save of an invalid value warns exactly once, although the
	 * sanitize callback runs twice (update_option on a missing option row
	 * falls through to add_option, which sanitizes again).
	 */
	public function test_first_ever_save_of_invalid_value_warns_once() {
		Admin_Settings::register_settings();

		update_option( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION, 'not a hostname' );

		$this->assertSame(
			'not a hostname',
			get_option( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION ),
			'The invalid value must still be saved on first-ever save.'
		);
		$this->assertCount(
			1,
			get_settings_errors( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION ),
			'The invalid-value warning must be queued exactly once even when the sanitizer runs twice.'
		);
	}

	/**
	 * A valid client ID produces no settings error.
	 */
	public function test_valid_client_id_saves_without_warning() {
		$sanitized_value = Admin_Settings::sanitize_google_client_api_id( '1234-abc.apps.googleusercontent.com' );

		$this->assertSame( '1234-abc.apps.googleusercontent.com', $sanitized_value );
		$this->assertCount(
			0,
			get_settings_errors( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION ),
			'A valid value must not surface a settings error.'
		);
	}

	/**
	 * The subscription page can live on the site or on an external platform,
	 * so any absolute http(s) URL is kept, and clearing the field restores the
	 * default scroll to the paywall.
	 */
	public function test_subscription_url_accepts_absolute_http_urls_and_empty() {
		Admin_Settings::register_settings();

		update_option( Admin_Settings::SUBSCRIPTION_URL_OPTION, '  https://subscribe.example.org/offers?plan=annual ' );
		$this->assertSame(
			'https://subscribe.example.org/offers?plan=annual',
			get_option( Admin_Settings::SUBSCRIPTION_URL_OPTION ),
			'An absolute https URL must be saved, trimmed.'
		);

		update_option( Admin_Settings::SUBSCRIPTION_URL_OPTION, '' );
		$this->assertSame( '', get_option( Admin_Settings::SUBSCRIPTION_URL_OPTION ), 'Clearing the field must save an empty value.' );
		$this->assertCount( 0, get_settings_errors( Admin_Settings::SUBSCRIPTION_URL_OPTION ), 'Valid values must not surface an error.' );
	}

	/**
	 * A value the reader cannot be sent to is refused with one error, and the
	 * previously saved URL stays in place.
	 *
	 * @dataProvider provide_unusable_subscription_urls
	 *
	 * @param string $submitted_value The value typed into the field.
	 */
	public function test_unusable_subscription_url_keeps_previous_value( $submitted_value ) {
		update_option( Admin_Settings::SUBSCRIPTION_URL_OPTION, 'https://example.org/subscribe' );
		Admin_Settings::register_settings();

		update_option( Admin_Settings::SUBSCRIPTION_URL_OPTION, $submitted_value );

		$this->assertSame(
			'https://example.org/subscribe',
			get_option( Admin_Settings::SUBSCRIPTION_URL_OPTION ),
			'An unusable value must not replace the saved URL.'
		);
		$settings_errors = get_settings_errors( Admin_Settings::SUBSCRIPTION_URL_OPTION );
		$this->assertCount( 1, $settings_errors, 'An unusable value must surface exactly one settings error.' );
		$this->assertSame( 'error', $settings_errors[0]['type'] );
	}

	/**
	 * A value written without the settings page, such as with WP-CLI, skips
	 * the sanitize callback, so the URL handed to the script is checked again.
	 */
	public function test_unusable_stored_subscription_url_is_not_handed_out() {
		update_option( Admin_Settings::SUBSCRIPTION_URL_OPTION, 'subscribe-page' );

		$this->assertSame( '', Admin_Settings::get_subscription_url(), 'A stored value that is not an absolute http(s) URL must not reach the script.' );
	}

	/**
	 * Values the subscription URL field must refuse.
	 *
	 * @return array[]
	 */
	public function provide_unusable_subscription_urls() {
		return array(
			'bare path'         => array( 'subscribe-page' ),
			'relative path'     => array( '/subscribe' ),
			'javascript scheme' => array( 'javascript:alert(1)' ),
			'no host'           => array( 'https://' ),
		);
	}

	/**
	 * The field renders the stored value in an input named after the option.
	 */
	public function test_field_renders_option_value() {
		update_option( Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION, '1234-abc.apps.googleusercontent.com' );

		ob_start();
		Admin_Settings::render_google_client_api_id_field();
		$field_html = ob_get_clean();

		$this->assertStringContainsString(
			'name="' . Admin_Settings::GOOGLE_CLIENT_API_ID_OPTION . '"',
			$field_html,
			'The input must post back to the option name.'
		);
		$this->assertStringContainsString(
			'value="1234-abc.apps.googleusercontent.com"',
			$field_html,
			'The input must be pre-filled with the stored client ID.'
		);
	}
}
