<?php
/**
 * User events module (lean frontend class).
 *
 * @package GTM4WP
 * @author Thomas Geiger
 * @copyright 2013- Geiger Tamás e.v. (Thomas Geiger s.e.)
 * @license GNU General Public License, version 3
 */

namespace GTM4WP\Modules\UserEvents;

use GTM4WP\Frontend\ScriptTag;
use GTM4WP\Module\AbstractModule;
use GTM4WP\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Fires data layer events on user login and registration and loads the
 * form move tracker script. Port of gtm4wp_wp_login(), gtm4wp_user_register(),
 * gtm4wp_wp_init() and the event parts of gtm4wp_wp_footer() from 1.x.
 */
final class UserEventsModule extends AbstractModule {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'user-events';
	}

	/**
	 * Option defaults, 1.x compatible.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		return array(
			GTM4WP_OPTION_EVENTS_FORMMOVE            => false,
			GTM4WP_OPTION_EVENTS_FORMMOVE_FILLEDONLY => false,
			GTM4WP_OPTION_EVENTS_NEWUSERREG          => false,
			GTM4WP_OPTION_EVENTS_USERLOGIN           => false,
		);
	}

	/**
	 * Registers the frontend hooks.
	 *
	 * @return void
	 */
	protected function register_frontend_hooks(): void {
		// template_redirect, not init (#278): init also runs on a REST request,
		// which never prints the footer, so the event would be consumed unseen.
		add_action( 'template_redirect', array( $this, 'clear_event_cookies' ) );
		add_action( 'wp_footer', array( $this, 'output_event_scripts' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		if ( $this->opt( GTM4WP_OPTION_EVENTS_USERLOGIN ) ) {
			add_action( 'wp_login', array( $this, 'on_login' ) );
		}

		if ( $this->opt( GTM4WP_OPTION_EVENTS_NEWUSERREG ) ) {
			add_action( 'user_register', array( $this, 'on_register' ) );
		}
	}

	/**
	 * Admin schema class name.
	 *
	 * @return string
	 */
	public function admin_schema(): string {
		return AdminSchema::class;
	}

	/**
	 * Loads the form move tracker script when enabled.
	 *
	 * @return void
	 */
	public function enqueue_scripts(): void {
		if ( $this->opt( GTM4WP_OPTION_EVENTS_FORMMOVE ) ) {
			$in_footer = (bool) apply_filters( 'gtm4wp_' . GTM4WP_OPTION_EVENTS_FORMMOVE, true );
			$this->enqueue_script( 'gtm4wp-form-move-tracker', 'gtm4wp-form-move-tracker.js', array(), $in_footer );

			// `var`, so it really is a window property the tracker can read as
			// window.gtm4wp_form_move_config; a top-level `const` never is (RI-14).
			$config = array(
				'filledOnly' => (bool) $this->opt( GTM4WP_OPTION_EVENTS_FORMMOVE_FILLEDONLY ),
			);

			wp_add_inline_script(
				'gtm4wp-form-move-tracker',
				'var gtm4wp_form_move_config = ' . ScriptTag::json_literal( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS ) . ';',
				'before'
			);
		}
	}

	/**
	 * Sets a cookie so that the next page load can fire a GTM event after a user has been logged in.
	 *
	 * The Secure flag needs BOTH an https home URL and is_ssl(): the cookie is
	 * written on the login page (TLS under FORCE_SSL_ADMIN even on an http site)
	 * and read on the front end, so is_ssl() alone would set a flag the http
	 * pages never send back. Deliberately unlike the other cookie writers (#214).
	 *
	 * @return void
	 */
	public function on_login(): void {
		setcookie(
			'gtm4wp_user_logged_in',
			'1',
			0,
			'/',
			'',
			( false !== strstr( get_option( 'home' ), 'https:' ) ) && is_ssl(),
			true
		);
	}

	/**
	 * Sets a cookie so that the next page load can fire a GTM event after a new user has been registered.
	 *
	 * Only for the registrant's own browser: user_register also fires when a
	 * logged-in administrator creates the account (REST, a React admin UI), and
	 * the cookie would then ride the creator's response (#279). A front-end
	 * registration runs logged out, so it still qualifies.
	 *
	 * @param int $user_id The new user's id, as user_register passes it.
	 * @return void
	 */
	public function on_register( $user_id = 0 ): void {
		if ( is_user_logged_in() && get_current_user_id() !== (int) $user_id ) {
			return;
		}

		setcookie(
			'gtm4wp_user_registered',
			'1',
			0,
			'/',
			'',
			( false !== strstr( get_option( 'home' ), 'https:' ) ) && is_ssl(),
			true
		);
	}

	/**
	 * Expires the event cookies on template_redirect, before the page that
	 * prints the event is sent ($_COOKIE still carries them for the footer).
	 *
	 * @return void
	 */
	public function clear_event_cookies(): void {
		// Core runs template_redirect before its HEAD exit and its robots,
		// favicon, feed and trackback handlers, none of which prints the footer
		// (#654); clearing there would lose the event.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'HEAD' === $method || is_robots() || is_favicon() || is_feed() || is_trackback() ) {
			return;
		}

		// This page prints the event in its footer, so no page cache may store it
		// and replay it to the next visitor (#405, as #44 did for the cart).
		if ( array_key_exists( 'gtm4wp_user_logged_in', $_COOKIE ) || array_key_exists( 'gtm4wp_user_registered', $_COOKIE ) ) {
			\GTM4WP\Ecommerce\Helpers::keep_out_of_page_caches();
			nocache_headers();
		}

		if ( array_key_exists( 'gtm4wp_user_logged_in', $_COOKIE ) ) {
			setcookie(
				'gtm4wp_user_logged_in',
				'',
				-10000,
				'/',
				'',
				( false !== strstr( get_option( 'home' ), 'https:' ) ) && is_ssl(),
				true
			);
		}

		if ( array_key_exists( 'gtm4wp_user_registered', $_COOKIE ) ) {
			setcookie(
				'gtm4wp_user_registered',
				'',
				-10000,
				'/',
				'',
				( false !== strstr( get_option( 'home' ), 'https:' ) ) && is_ssl(),
				true
			);
		}
	}

	/**
	 * Outputs the login and registration event scripts in the footer.
	 * Port of the event parts of gtm4wp_wp_footer() from 1.x.
	 *
	 * @return void
	 */
	public function output_event_scripts(): void {
		$frontend = Plugin::instance()->frontend();
		if ( null === $frontend ) {
			return;
		}

		$script_tag     = $frontend->script_tag();
		$datalayer_name = $frontend->datalayer()->name();

		if ( $this->opt( GTM4WP_OPTION_EVENTS_USERLOGIN ) ) {
			$user_logged_in = array_key_exists( 'gtm4wp_user_logged_in', $_COOKIE ) ?
				filter_var( wp_unslash( $_COOKIE['gtm4wp_user_logged_in'] ), FILTER_VALIDATE_INT )
				: 0;

			if ( $user_logged_in ) {
				$event_script = '
' . $script_tag->opening_tag() . '
	if ( window.' . esc_js( $datalayer_name ) . ' ) {
		window.' . esc_js( $datalayer_name ) . ".push({
			'event': 'gtm4wp.userLoggedIn'
		});
	}
</script>";

				$script_tag->print_script_block( $event_script );

				unset( $_COOKIE['gtm4wp_user_logged_in'] );
			}
		}

		if ( $this->opt( GTM4WP_OPTION_EVENTS_NEWUSERREG ) ) {
			$user_registered = array_key_exists( 'gtm4wp_user_registered', $_COOKIE ) ?
				filter_var( wp_unslash( $_COOKIE['gtm4wp_user_registered'] ), FILTER_VALIDATE_INT )
				: 0;

			if ( $user_registered ) {
				$event_script = '
' . $script_tag->opening_tag() . '
	if ( window.' . esc_js( $datalayer_name ) . ' ) {
		window.' . esc_js( $datalayer_name ) . ".push({
			'event': 'gtm4wp.userRegistered'
		});
	}
</script>";

				$script_tag->print_script_block( $event_script );

				unset( $_COOKIE['gtm4wp_user_registered'] );
			}
		}
	}
}
