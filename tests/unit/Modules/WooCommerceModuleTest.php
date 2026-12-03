<?php
/**
 * Unit tests for the WooCommerce module class methods.
 *
 * @package GTM4WP
 */

namespace GTM4WP\Tests\unit\Modules;

use Brain\Monkey\Functions;
use GTM4WP\Modules\WooCommerce\WooCommerceModule;
use GTM4WP\Options\Options;
use GTM4WP\Tests\unit\TestCase;
use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;

require_once __DIR__ . '/wc-blocks-stub.php';

/**
 * Covers WooCommerceModule::filter_is_order_received_page() (custom order-received
 * page promotion) and is_block_cart_or_checkout() (block vs. classic detection
 * that decides which tracker bundle loads).
 */
final class WooCommerceModuleTest extends TestCase {

	/**
	 * Snapshot of $_COOKIE, restored in tearDown (TS-7).
	 *
	 * @var array<string, mixed>
	 */
	private array $cookie_backup = array();

	protected function setUp(): void {
		parent::setUp();

		// Reset the block-detection stub between tests (TS-7 isolation).
		CartCheckoutUtils::$checkout_block = false;
		CartCheckoutUtils::$cart_block     = false;

		$this->cookie_backup = $_COOKIE;
		$_COOKIE             = array();

		// Stubbed in our own setUp rather than relied on from another file
		// (TS-16). The default is the case that matters most for #124: an
		// anonymous visitor who has never touched the shop.
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		// The block context resolver asks is_order_received_page() before any
		// other page predicate, so every page test reaches it. Default to the
		// ordinary case; the order-received tests override it.
		Functions\when( 'is_order_received_page' )->justReturn( false );
	}

	protected function tearDown(): void {
		$_COOKIE = $this->cookie_backup;

		parent::tearDown();
	}

	/**
	 * Builds a WooCommerceModule with the given stored options injected, without
	 * booting its frontend hooks (which require the Plugin singleton).
	 *
	 * @param array<string, mixed> $stored Stored option values.
	 * @return WooCommerceModule
	 */
	private function make_module( array $stored = array() ): WooCommerceModule {
		Functions\when( 'get_option' )->justReturn( $stored );

		$module     = new WooCommerceModule();
		$reflection = new \ReflectionProperty( $module, 'options' );
		$reflection->setValue( $module, new Options( $module->defaults() ) );

		return $module;
	}

	/**
	 * Values an earlier callback on the global-vars filter can return instead
	 * of an array; a key write on any of them stopped every page (#703).
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function non_array_global_vars(): array {
		return array(
			'string' => array( 'x' ),
			'int'    => array( 3 ),
			'true'   => array( true ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'non_array_global_vars' )]
	public function test_add_global_vars_survives_a_non_array_from_an_earlier_callback( $earlier ): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );

		$vars = $this->make_module()->add_global_vars( $earlier );

		$this->assertIsArray( $vars );
		$this->assertSame( 'EUR', $vars['gtm4wp_currency'] );
	}

	public function test_add_global_vars_exposes_the_remarketing_id_prefix(): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );

		$module = $this->make_module(
			array( GTM4WP_OPTION_INTEGRATE_WCREMPRODIDPREFIX => 'woocommerce_gpf_' )
		);

		$vars = $module->add_global_vars( array() );

		// The prefix must be localized so the found_variation handler can re-apply it
		// to a selected variation's id (#383).
		$this->assertSame( 'woocommerce_gpf_', $vars['gtm4wp_remarketing_prod_id_prefix'] );
	}

	public function test_add_global_vars_remarketing_prefix_defaults_to_empty(): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );

		$vars = $this->make_module()->add_global_vars( array() );

		$this->assertSame( '', $vars['gtm4wp_remarketing_prod_id_prefix'] );
	}

	public function test_add_global_vars_list_attribution_flag_reflects_the_opt_in(): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );

		// Opt-in ON: emit 1 so the tracker persists list attribution across the funnel (#405).
		$on = $this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCLISTATTRIBUTION => true ) );
		$this->assertSame( 1, $on->add_global_vars( array() )['gtm4wp_list_attribution'] );

		// Default OFF: emit 0 so the tracker never writes or reads the attribution cookie.
		$off = $this->make_module();
		$this->assertSame( 0, $off->add_global_vars( array() )['gtm4wp_list_attribution'] );
	}

	public function test_add_global_vars_checkoutwc_flag_reflects_the_opt_in(): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );

		// Opt-in ON: emit 1 so the checkout-step events also bind to CheckoutWC's cfw_step_changed (#385).
		$on = $this->make_module( array( GTM4WP_OPTION_INTEGRATE_WC_CHECKOUTWC => true ) );
		$this->assertSame( 1, $on->add_global_vars( array() )['gtm4wp_checkoutwc'] );

		// Default OFF: emit 0 so the CheckoutWC bridge stays inert.
		$off = $this->make_module();
		$this->assertSame( 0, $off->add_global_vars( array() )['gtm4wp_checkoutwc'] );
	}

	/**
	 * ContainerCode::header_top() prints each of these as a top-level `const`, which
	 * binds lexically and never becomes a property of window - so the JS trackers
	 * read them as BARE identifiers, and .eslintrc.js repeats the same list to make
	 * `no-undef` catch a misspelled read (plus a rule forbidding the `window.`
	 * spelling, which is how three of them once shipped dead).
	 *
	 * Nothing in either language can see a rename on THIS side: PHP would happily
	 * emit the new name and the tracker would go on reading the old one, silently.
	 * Pinning the set as a literal makes a rename a deliberate three-place edit
	 * (here, the module, .eslintrc.js) rather than a silent break of the tracker.
	 */
	public function test_add_global_vars_emits_the_names_the_frontend_trackers_read(): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );

		$this->assertSame(
			array(
				'gtm4wp_use_sku_instead',
				'gtm4wp_currency',
				'gtm4wp_product_per_impression',
				'gtm4wp_clear_ecommerce',
				'gtm4wp_datalayer_max_timeout',
				'gtm4wp_console_log',
				'gtm4wp_remarketing_prod_id_prefix',
				'gtm4wp_list_attribution',
				'gtm4wp_checkoutwc',
			),
			array_keys( $this->make_module()->add_global_vars( array() ) )
		);
	}

	/**
	 * #399: the custom order-received page renders the buyer's order data and
	 * purchase, so it is kept out of page caches like WooCommerce's own page.
	 * Separate process: DONOTCACHEPAGE is a constant.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_custom_order_received_page_is_kept_out_of_page_caches(): void {
		Functions\when( 'is_page' )->alias( static fn ( $id ) => 42 === $id );
		Functions\expect( 'nocache_headers' )->once();

		$this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCCUSTOMORDERRECEIVEDPAGE => '42' ) )
			->prevent_caching_custom_received_page();

		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	/**
	 * Captures the names setcookie() is called with.
	 *
	 * @param array<int, string> $names Receives the cookie names, by reference.
	 * @return void
	 */
	private function capture_cookie_names( array &$names ): void {
		Functions\when( 'is_ssl' )->justReturn( false );
		Functions\when( 'setcookie' )->alias(
			static function ( $name ) use ( &$names ) {
				$names[] = $name;
				return true;
			}
		);
	}

	public function test_order_received_view_flags_the_oneshot_cookie_before_output(): void {
		// #697: the render-time seed runs during output; the cookie must already be set.
		$names = array();
		$this->capture_cookie_names( $names );
		Functions\when( 'is_order_received_page' )->justReturn( true );
		Functions\when( 'headers_sent' )->justReturn( false );

		$this->make_module()->flag_order_received_oneshot();

		$this->assertSame( array( \GTM4WP\Modules\WooCommerce\Helpers::ONESHOT_EVENT_COOKIE ), $names );

		// The seed in wp_head, after headers went out, is a no-op but finds the cookie set.
		Functions\when( 'headers_sent' )->justReturn( true );
		\GTM4WP\Modules\WooCommerce\Helpers::flag_oneshot_event( true );

		$this->assertCount( 1, $names );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- test assertion reading the value the code under test just set.
		$this->assertSame( '1', $_COOKIE[ \GTM4WP\Modules\WooCommerce\Helpers::ONESHOT_EVENT_COOKIE ] ?? null );
	}

	public function test_other_views_do_not_flag_the_oneshot_cookie(): void {
		$names = array();
		$this->capture_cookie_names( $names );
		Functions\when( 'headers_sent' )->justReturn( false );

		$this->make_module()->flag_order_received_oneshot();

		$this->assertSame( array(), $names );
		$this->assertArrayNotHasKey( \GTM4WP\Modules\WooCommerce\Helpers::ONESHOT_EVENT_COOKIE, $_COOKIE );
	}

	public function test_custom_order_received_page_flags_the_oneshot_cookie(): void {
		// The custom page reaches the pre-flag through the module's own filter.
		$names  = array();
		$module = $this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCCUSTOMORDERRECEIVEDPAGE => '42' ) );
		$this->capture_cookie_names( $names );
		Functions\when( 'headers_sent' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_page' )->alias( static fn ( $id ) => 42 === $id );
		Functions\when( 'is_order_received_page' )->alias( static fn () => $module->filter_is_order_received_page( false ) );

		$module->flag_order_received_oneshot();

		$this->assertSame( array( \GTM4WP\Modules\WooCommerce\Helpers::ONESHOT_EVENT_COOKIE ), $names );
	}

	public function test_other_pages_stay_cacheable(): void {
		Functions\when( 'is_page' )->alias( static fn ( $id ) => 99 === $id );
		Functions\expect( 'nocache_headers' )->never();

		$this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCCUSTOMORDERRECEIVEDPAGE => '42' ) )
			->prevent_caching_custom_received_page();
	}

	public function test_keeps_true_when_woocommerce_already_says_order_received(): void {
		$module = $this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCCUSTOMORDERRECEIVEDPAGE => '42' ) );

		// Never downgrade WooCommerce's own positive result, whatever page we are on.
		$this->assertTrue( $module->filter_is_order_received_page( true ) );
	}

	public function test_promotes_the_configured_custom_page(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_page' )->alias( static fn ( $id ) => 42 === $id );

		$module = $this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCCUSTOMORDERRECEIVEDPAGE => '42' ) );

		$this->assertTrue( $module->filter_is_order_received_page( false ), 'The configured custom page must be treated as the order-received page.' );
	}

	public function test_does_not_promote_other_pages(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_page' )->alias( static fn ( $id ) => 42 === $id );

		$module = $this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCCUSTOMORDERRECEIVEDPAGE => '42' ) );

		// A different page (99) is not the configured custom order-received page.
		Functions\when( 'is_page' )->alias( static fn ( $id ) => 99 === $id );
		$this->assertFalse( $module->filter_is_order_received_page( false ) );
	}

	public function test_never_promotes_in_the_admin(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_page' )->justReturn( true );

		$module = $this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCCUSTOMORDERRECEIVEDPAGE => '42' ) );

		$this->assertFalse( $module->filter_is_order_received_page( false ), 'The custom-page promotion must not run on admin screens.' );
	}

	public function test_block_checkout_page_is_detected(): void {
		CartCheckoutUtils::$checkout_block = true;
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'is_order_received_page' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );

		$this->assertTrue( ( new WooCommerceModule() )->is_block_cart_or_checkout() );
	}

	public function test_block_cart_page_is_detected(): void {
		CartCheckoutUtils::$cart_block = true;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( true );

		$this->assertTrue( ( new WooCommerceModule() )->is_block_cart_or_checkout() );
	}

	public function test_classic_checkout_is_not_treated_as_block(): void {
		// The utils report the classic (shortcode) checkout.
		CartCheckoutUtils::$checkout_block = false;
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'is_order_received_page' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );

		$this->assertFalse( ( new WooCommerceModule() )->is_block_cart_or_checkout() );
	}

	public function test_order_received_page_is_not_treated_as_block_checkout(): void {
		CartCheckoutUtils::$checkout_block = true;
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'is_order_received_page' )->justReturn( true );
		Functions\when( 'is_cart' )->justReturn( false );

		$this->assertFalse(
			( new WooCommerceModule() )->is_block_cart_or_checkout(),
			'The order-received endpoint is excluded; its purchase event is server-side.'
		);
	}

	/**
	 * The RI-28 overlap on the thank-you page: a store where is_cart() is true
	 * while the checkout renders answers all three predicates true there. The
	 * page must resolve as order-received on the block side too, or it drops
	 * the classic tracker and loads the block tracker in its cart context.
	 */
	public function test_order_received_page_is_not_treated_as_block_cart_when_is_cart_overlaps(): void {
		CartCheckoutUtils::$checkout_block = true;
		CartCheckoutUtils::$cart_block     = true;
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'is_order_received_page' )->justReturn( true );
		Functions\when( 'is_cart' )->justReturn( true );

		$this->assertFalse(
			( new WooCommerceModule() )->is_block_cart_or_checkout(),
			'The order-received endpoint is decided ahead of both the checkout and the cart arm.'
		);
	}

	public function test_non_cart_checkout_page_is_not_block(): void {
		CartCheckoutUtils::$checkout_block = true;
		CartCheckoutUtils::$cart_block     = true;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );

		$this->assertFalse( ( new WooCommerceModule() )->is_block_cart_or_checkout() );
	}

	/**
	 * Drives enqueue_scripts() with the script machinery stubbed, capturing which
	 * bundles were enqueued and the inline "window.gtm4wp_blocks_context" it sets.
	 *
	 * @param WooCommerceModule $module     The module under test.
	 * @param bool              $is_product Whether the request is a product page.
	 * @return array{scripts: array<int, string>, inline: array<string, string>, args: array<string, mixed>}
	 */
	private function run_enqueue( WooCommerceModule $module, bool $is_product = false ): array {
		$enqueued = array();
		$inline   = array();
		$args     = array();

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'plugins_url' )->justReturn( 'https://example.com/build/x.js' );
		// TS-16: stubbed here rather than relied on from another test file. The
		// block tracker is told where the Store API cart lives, because a site can
		// move the REST root and a guessed address would 404 in silence.
		Functions\when( 'rest_url' )->alias( static fn ( $path = '' ) => 'https://example.com/wp-json/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'wp_json_encode' )->alias(
			static fn ( $data, $options = 0 ) => json_encode( $data, $options ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle, $src = '', $deps = array(), $ver = false, $script_args = array() ) use ( &$enqueued, &$args ) {
				$enqueued[]      = $handle;
				$args[ $handle ] = $script_args;
			}
		);
		// UC-3: WordPress keeps every inline script attached to a handle and prints
		// them together, so the double concatenates in call order instead of
		// keeping only the last one. Overwriting made a second attachment on the
		// same handle invisible here while both reach the page in production.
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $code = '', $position = 'after' ) use ( &$inline ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- mock matches the real wp_add_inline_script() signature
				$inline[ $handle ] = ( $inline[ $handle ] ?? '' ) . $code;
			}
		);

		// #405 reaches for this conditional tag when deciding whether the shared
		// helper has to be parsed before the inline data layer pushes. Stubbed here,
		// from the caller's argument, so no case depends on another file having
		// defined it first and none can be reordered into a different answer.
		Functions\when( 'is_product' )->justReturn( $is_product );

		$module->enqueue_scripts();

		return array(
			'scripts' => $enqueued,
			'inline'  => $inline,
			'args'    => $args,
		);
	}

	/**
	 * #463: the Cart page must receive its own context, not the merged
	 * "cartcheckout" one - the tracker used to tell Cart and Checkout apart by the
	 * presence of the wc/store/payment store, which WooCommerce registers on the
	 * Cart page too, so the merged context fired the checkout-step events there.
	 */
	/**
	 * The block tracker falls back to reading the cart from the Store API on a
	 * store that never registers the wc/store/cart data store (a store whose
	 * blocks are built on the Interactivity API), so it has to be told where that
	 * cart lives. Reported on the wordpress.org forum as add_to_cart and
	 * remove_from_cart never firing anywhere on such a store.
	 */
	public function test_block_tracker_is_told_where_the_store_api_cart_is(): void {
		CartCheckoutUtils::$cart_block = true;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( true );
		Functions\when( 'is_order_received_page' )->justReturn( false );

		$result = $this->run_enqueue( $this->make_module() );
		$inline = $result['inline']['gtm4wp-woocommerce-blocks'];

		// TC-2: the expectation is built with the same encoder the source uses, so
		// the assertion pins the literal without hand-typing its escapes. The
		// encoder is the one run_enqueue() stubbed just above.
		$expected_url = wp_json_encode(
			'https://example.com/wp-json/wc/store/v1/cart',
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS
		);

		$this->assertStringContainsString( 'window.gtm4wp_store_api_cart_url = ' . $expected_url . ';', $inline, 'The address must come from rest_url(), so a moved REST root still resolves.' );
		// The context is set in the same inline block and must survive beside it.
		$this->assertStringContainsString( 'window.gtm4wp_blocks_context', $inline );
	}

	public function test_block_cart_page_loads_block_tracker_in_cart_context(): void {
		CartCheckoutUtils::$cart_block = true;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( true );
		Functions\when( 'is_order_received_page' )->justReturn( false );

		$result = $this->run_enqueue( $this->make_module() );

		$this->assertContains( 'gtm4wp-woocommerce-blocks', $result['scripts'] );
		$this->assertNotContains( 'gtm4wp-woocommerce', $result['scripts'], 'The classic tracker is skipped on a block Cart page (no double counting).' );
		$this->assertStringContainsString( '"cart"', $result['inline']['gtm4wp-woocommerce-blocks'] );
		$this->assertStringNotContainsString( 'cartcheckout', $result['inline']['gtm4wp-woocommerce-blocks'], 'The merged 2.0.0 context value must not come back (#463).' );
		$this->assertStringNotContainsString( 'minicart', $result['inline']['gtm4wp-woocommerce-blocks'] );
	}

	public function test_block_checkout_page_loads_block_tracker_in_checkout_context(): void {
		CartCheckoutUtils::$checkout_block = true;
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'is_order_received_page' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );

		$result = $this->run_enqueue( $this->make_module() );

		$this->assertContains( 'gtm4wp-woocommerce-blocks', $result['scripts'] );
		$this->assertNotContains( 'gtm4wp-woocommerce', $result['scripts'], 'The classic tracker is skipped on a block Checkout page (no double counting).' );
		$this->assertStringContainsString( '"checkout"', $result['inline']['gtm4wp-woocommerce-blocks'] );
		$this->assertStringNotContainsString( 'cartcheckout', $result['inline']['gtm4wp-woocommerce-blocks'], 'The merged 2.0.0 context value must not come back (#463).' );
	}

	/**
	 * U182: a block cart/checkout setting says nothing about a Mini-Cart in the
	 * header. Loading the block tracker (and wp-data) on that inference put the
	 * wp-data stack on every page of such a store, Mini-Cart or not.
	 */
	public function test_block_store_ordinary_page_without_mini_cart_loads_classic_tracker_only(): void {
		CartCheckoutUtils::$cart_block     = true;
		CartCheckoutUtils::$checkout_block = true;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );

		$result = $this->run_enqueue( $this->make_module() );

		$this->assertContains( 'gtm4wp-woocommerce', $result['scripts'] );
		$this->assertNotContains( 'gtm4wp-woocommerce-blocks', $result['scripts'], 'Only a rendered Mini-Cart block loads the minicart tracker.' );
	}

	/**
	 * Renders the Mini-Cart block through enqueue_minicart_tracker() with the
	 * script machinery stubbed, capturing the enqueued handles, their
	 * dependencies and the inline context.
	 *
	 * @param string $block_content    The rendered Mini-Cart markup.
	 * @param bool   $already_enqueued Whether the block tracker is already queued.
	 * @return array{returned: mixed, deps: array<string, array<int, string>>, inline: array<string, string>}
	 */
	private function render_mini_cart( string $block_content, bool $already_enqueued = false ): array {
		$deps   = array();
		$inline = array();

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'plugins_url' )->justReturn( 'https://example.com/build/x.js' );
		Functions\when( 'rest_url' )->alias( static fn ( $path = '' ) => 'https://example.com/wp-json/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'wp_json_encode' )->alias(
			static fn ( $data, $options = 0 ) => json_encode( $data, $options ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		);
		Functions\when( 'wp_script_is' )->justReturn( $already_enqueued );
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle, $src = '', $script_deps = array() ) use ( &$deps ) {
				$deps[ $handle ] = $script_deps;
			}
		);
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $code = '' ) use ( &$inline ) {
				$inline[ $handle ] = ( $inline[ $handle ] ?? '' ) . $code;
			}
		);

		$returned = $this->make_module()->enqueue_minicart_tracker( $block_content );

		return array(
			'returned' => $returned,
			'deps'     => $deps,
			'inline'   => $inline,
		);
	}

	/**
	 * U182: the Interactivity API Mini-Cart (WooCommerce 10.4+, the only one
	 * since 11.1) keeps no wp.data store, so the tracker must not pull in the
	 * wp-data stack for it - the bundle reads that cart through the Store API.
	 */
	public function test_interactivity_api_mini_cart_loads_minicart_tracker_without_wp_data(): void {
		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'is_checkout' )->justReturn( false );
		$markup = '<div data-wp-interactive="woocommerce/mini-cart" class="wc-block-mini-cart"></div>';

		$result = $this->render_mini_cart( $markup );

		$this->assertSame( $markup, $result['returned'], 'The block markup passes through untouched.' );
		$this->assertArrayHasKey( 'gtm4wp-woocommerce-blocks', $result['deps'] );
		$this->assertNotContains( 'wp-data', $result['deps']['gtm4wp-woocommerce-blocks'] );
		$this->assertContains( 'gtm4wp-ecommerce-generic', $result['deps']['gtm4wp-woocommerce-blocks'] );
		$this->assertStringContainsString( '"minicart"', $result['inline']['gtm4wp-woocommerce-blocks'] );
	}

	/**
	 * The React Mini-Cart (WooCommerce before 11.1) keeps its cart in the
	 * wc/store/cart data store, which the tracker reads through wp.data.
	 */
	public function test_react_mini_cart_loads_minicart_tracker_with_wp_data(): void {
		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'is_checkout' )->justReturn( false );

		$result = $this->render_mini_cart( '<div class="wc-block-mini-cart wp-block-woocommerce-mini-cart" data-attributes="{}"></div>' );

		$this->assertContains( 'wp-data', $result['deps']['gtm4wp-woocommerce-blocks'] );
		$this->assertStringContainsString( '"minicart"', $result['inline']['gtm4wp-woocommerce-blocks'] );
	}

	/**
	 * U182, the other direction: a store with the classic cart and checkout can
	 * still put the Mini-Cart block in its header. The old setting-based gate
	 * never loaded the tracker there, so drawer removals went unreported.
	 */
	public function test_mini_cart_on_classic_store_loads_minicart_tracker(): void {
		CartCheckoutUtils::$cart_block     = false;
		CartCheckoutUtils::$checkout_block = false;
		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'is_checkout' )->justReturn( false );

		$result = $this->render_mini_cart( '<div data-wp-interactive="woocommerce/mini-cart"></div>' );

		$this->assertArrayHasKey( 'gtm4wp-woocommerce-blocks', $result['deps'] );
	}

	/**
	 * WooCommerce renders the Mini-Cart inert on the Cart and Checkout pages,
	 * and those pages load their own tracker; a second copy would double count.
	 */
	public function test_mini_cart_on_cart_or_checkout_page_loads_nothing(): void {
		$markup = '<div data-wp-interactive="woocommerce/mini-cart"></div>';

		Functions\when( 'is_cart' )->justReturn( true );
		Functions\when( 'is_checkout' )->justReturn( false );
		$this->assertSame( array(), $this->render_mini_cart( $markup )['deps'], 'Cart page' );

		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'is_checkout' )->justReturn( true );
		$this->assertSame( array(), $this->render_mini_cart( $markup )['deps'], 'Checkout page' );
	}

	public function test_empty_or_repeated_mini_cart_loads_nothing(): void {
		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'is_checkout' )->justReturn( false );

		// Empty output: WooCommerce did not render it (coming-soon mode).
		$empty = $this->render_mini_cart( '' );
		$this->assertSame( '', $empty['returned'] );
		$this->assertSame( array(), $empty['deps'] );

		// A second Mini-Cart on the page: the tracker and its context are already in.
		$repeat = $this->render_mini_cart( '<div data-wp-interactive="woocommerce/mini-cart"></div>', true );
		$this->assertSame( array(), $repeat['deps'] );
		$this->assertSame( array(), $repeat['inline'] );
	}

	public function test_classic_store_ordinary_page_loads_classic_tracker_only(): void {
		// Neither cart nor checkout is block-based: the block tracker never loads.
		CartCheckoutUtils::$cart_block     = false;
		CartCheckoutUtils::$checkout_block = false;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );

		$result = $this->run_enqueue( $this->make_module() );

		$this->assertContains( 'gtm4wp-woocommerce', $result['scripts'] );
		$this->assertNotContains( 'gtm4wp-woocommerce-blocks', $result['scripts'] );
		$this->assertArrayNotHasKey( 'gtm4wp-woocommerce-blocks', $result['inline'] );
	}

	/**
	 * The classic tracker needs the Store API cart address as well: a block
	 * product page on an otherwise classic store adds a variable product through
	 * the Interactivity API, and the tracker resolves the variation from the
	 * cart line it fetches there. Every JS case hand-sets the global, so this
	 * is the only pin on the attachment - it was deletable green (T87).
	 */
	public function test_classic_tracker_is_told_where_the_store_api_cart_is(): void {
		CartCheckoutUtils::$cart_block     = false;
		CartCheckoutUtils::$checkout_block = false;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );

		$result = $this->run_enqueue( $this->make_module() );

		$expected_url = wp_json_encode(
			'https://example.com/wp-json/wc/store/v1/cart',
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS
		);

		$this->assertArrayHasKey( 'gtm4wp-woocommerce', $result['inline'] );
		$this->assertStringContainsString(
			'window.gtm4wp_store_api_cart_url = ' . $expected_url . ';',
			$result['inline']['gtm4wp-woocommerce'],
			'The classic handle carries the same window property the blocks handle does.'
		);
	}

	/**
	 * #405: the product-detail view_item push is wrapped in a helper that
	 * gtm4wp-ecommerce-generic.js defines, and that push is an inline script with no
	 * src - it executes while the document is parsed, before any deferred bundle. So
	 * on this one page the helper must NOT be deferred, or the wrapper resolves to
	 * its identity fallback and the attribution is silently lost on every product
	 * view. The deferred default everywhere else is asserted by its sibling below,
	 * because dropping defer site-wide would be a real cost paid for nothing.
	 *
	 * @return void
	 */
	public function test_product_page_loads_the_shared_helper_blocking_for_list_attribution(): void {
		$this->stub_ordinary_page();

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE  => true,
					GTM4WP_OPTION_INTEGRATE_WCLISTATTRIBUTION => true,
				)
			),
			true
		);

		$this->assertContains( 'gtm4wp-ecommerce-generic', $result['scripts'] );
		$this->assertArrayNotHasKey(
			'strategy',
			$result['args']['gtm4wp-ecommerce-generic'],
			'The helper must be parser-blocking on a product page, or the inline push runs first.'
		);
	}

	public function test_shared_helper_stays_deferred_without_the_list_attribution_option(): void {
		$this->stub_ordinary_page();

		$result = $this->run_enqueue(
			$this->make_module( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) ),
			true
		);

		$this->assertSame(
			'defer',
			$result['args']['gtm4wp-ecommerce-generic']['strategy'] ?? null,
			'With the opt-in off there is no wrapped push, so nothing justifies blocking.'
		);
	}

	public function test_shared_helper_stays_deferred_off_the_product_page(): void {
		$this->stub_ordinary_page();

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE  => true,
					GTM4WP_OPTION_INTEGRATE_WCLISTATTRIBUTION => true,
				)
			),
			false
		);

		$this->assertSame(
			'defer',
			$result['args']['gtm4wp-ecommerce-generic']['strategy'] ?? null,
			'Only the product page carries a wrapped push; every other page keeps the deferred default.'
		);
	}

	/**
	 * The ordering hook is the other half of the same guarantee, and it is the half
	 * that can take the whole page down: WordPress silently drops a script whose
	 * dependency is unregistered, so declaring one where there is no wrapped push
	 * would risk deleting every data layer push for no benefit at all. It must
	 * therefore leave the push handle's dependency list alone on every page that
	 * does not carry one.
	 *
	 * @param array<string, mixed> $stored     Stored option values.
	 * @param bool                 $is_product Whether the request is a product page.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_pages_without_a_wrapped_push' )]
	public function test_push_handle_dependency_is_not_declared_without_a_wrapped_push( array $stored, bool $is_product ): void {
		$this->stub_ordinary_page();
		Functions\when( 'is_product' )->justReturn( $is_product );

		$push_script       = new \stdClass();
		$push_script->deps = array();

		$registry             = new \stdClass();
		$registry->registered = array( 'gtm4wp-additional-datalayer-pushes' => $push_script );

		Functions\when( 'wp_script_is' )->justReturn( true );
		Functions\when( 'wp_scripts' )->justReturn( $registry );

		$this->make_module( $stored )->order_generic_before_pushes();

		$this->assertSame( array(), $push_script->deps, 'Only a page with a wrapped push may constrain the push handle.' );
	}

	/**
	 * Option/page combinations that render no wrapped view_item push.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: bool}>
	 */
	public static function provide_pages_without_a_wrapped_push(): array {
		$on = array(
			GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE  => true,
			GTM4WP_OPTION_INTEGRATE_WCLISTATTRIBUTION => true,
		);

		return array(
			'not a product page'     => array( $on, false ),
			'list attribution off'   => array( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ), true ),
			'ecommerce tracking off' => array( array( GTM4WP_OPTION_INTEGRATE_WCLISTATTRIBUTION => true ), true ),
			'nothing enabled at all' => array( array(), true ),
		);
	}

	/**
	 * Sets the page context the enqueue path reads, so the cache-safe cases below are
	 * not accidentally testing a block Cart/Checkout page.
	 *
	 * @return void
	 */
	private function stub_ordinary_page(): void {
		CartCheckoutUtils::$cart_block     = false;
		CartCheckoutUtils::$checkout_block = false;
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );
	}

	/**
	 * Issue #398: the two ends of the cart-fragments delivery channel load TOGETHER.
	 *
	 * WooCommerce enqueues wc-cart-fragments only from WC_Widget_Cart::widget(), which
	 * bails when woocommerce_widget_cart_is_hidden is true (default:
	 * is_cart() || is_checkout()), and the Mini-Cart block never enqueues it at all. So
	 * without our own enqueue the customer/cart block silently never arrived on a page
	 * load. The runtime that reads the fragment and the script that fetches it are
	 * useless apart, which is why both are asserted in one test.
	 *
	 * Since #124 the DELIVERING end is additionally gated on the visitor already
	 * having WooCommerce state - WooCommerce's own cart-fragments script has no
	 * empty-cart bail-out, so an ungated enqueue costs every visitor of the store an
	 * uncached wc-ajax round trip per browser tab. The reading end is never gated.
	 *
	 * @return void
	 */
	public function test_cache_safe_mode_loads_both_ends_of_the_cart_fragments_channel(): void {
		$this->stub_ordinary_page();
		$_COOKIE['woocommerce_items_in_cart'] = '1';

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER     => true,
					GTM4WP_OPTION_INTEGRATE_WCCUSTOMERDATA => true,
				)
			)
		);

		$this->assertContains( 'gtm4wp-visitor-data', $result['scripts'], 'The reading end of the channel.' );
		$this->assertContains( 'wc-cart-fragments', $result['scripts'], 'The delivering end of the channel.' );
	}

	public function test_cart_content_option_alone_also_loads_the_channel(): void {
		// The condition is an OR, so the cart-content half needs its own case.
		$this->stub_ordinary_page();
		$_COOKIE['woocommerce_items_in_cart'] = '1';

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true,
					GTM4WP_OPTION_INTEGRATE_WCEINCLUDECARTINDL => true,
				)
			)
		);

		$this->assertContains( 'gtm4wp-visitor-data', $result['scripts'] );
		$this->assertContains( 'wc-cart-fragments', $result['scripts'] );
	}

	/**
	 * #124: a visitor with no WooCommerce state costs the store no cart-fragments
	 * request, while the reading end still loads.
	 *
	 * Both directions asserted (TS-2). The negative half is the finding; the
	 * positive half is what stops a future "just skip the whole channel" from
	 * passing this test, because the runtime is what delivers the very first
	 * cartData - WooCommerce's own wc-add-to-cart script splices our fragment in
	 * from the add-to-cart response, with no cart-fragments script involved.
	 *
	 * @return void
	 */
	public function test_cache_safe_mode_skips_cart_fragments_without_wc_state(): void {
		$this->stub_ordinary_page();

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER     => true,
					GTM4WP_OPTION_INTEGRATE_WCCUSTOMERDATA => true,
				)
			)
		);

		$this->assertContains( 'gtm4wp-visitor-data', $result['scripts'], 'The reading end is never gated.' );
		$this->assertNotContains(
			'wc-cart-fragments',
			$result['scripts'],
			'A visitor with no cart and no session must not pay WooCommerce cart-refresh request.'
		);
	}

	/**
	 * #124: a logged-in visitor opens the gate on its own, with no cookie at all.
	 *
	 * This is the case a cart-only gate would silently drop: the customer half of
	 * the payload is populated for a logged-in visitor whose cart is empty.
	 *
	 * @return void
	 */
	public function test_cache_safe_mode_loads_cart_fragments_for_a_logged_in_visitor(): void {
		$this->stub_ordinary_page();
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER     => true,
					GTM4WP_OPTION_INTEGRATE_WCCUSTOMERDATA => true,
				)
			)
		);

		$this->assertContains( 'wc-cart-fragments', $result['scripts'] );
	}

	/**
	 * #124: the WooCommerce session cookie opens the gate too - that is where a
	 * guest's checkout-entered customer fields live, so gating on the cart cookie
	 * alone would drop them. Matched by PREFIX, because WooCommerce appends
	 * COOKIEHASH to the name.
	 *
	 * @return void
	 */
	public function test_cache_safe_mode_loads_cart_fragments_for_a_guest_with_a_session(): void {
		$this->stub_ordinary_page();
		$_COOKIE['wp_woocommerce_session_2f1e3b4c5d6a7b8c9d0e1f2a3b4c5d6e'] = 'guest|||1|||2|||3';

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER     => true,
					GTM4WP_OPTION_INTEGRATE_WCCUSTOMERDATA => true,
				)
			)
		);

		$this->assertContains( 'wc-cart-fragments', $result['scripts'] );
	}

	/**
	 * T46: the third WC_STATE_COOKIES entry - woocommerce_cart_hash - opens the
	 * gate on its own. It was the one untested leg of visitor_has_wc_state():
	 * WooCommerce writes it beside the items-in-cart cookie but the two are not
	 * guaranteed to travel together, so dropping the entry would silently gate
	 * out a visitor whose only surviving cookie is the hash.
	 *
	 * @return void
	 */
	public function test_cache_safe_mode_loads_cart_fragments_for_the_cart_hash_cookie_alone(): void {
		$this->stub_ordinary_page();
		$_COOKIE['woocommerce_cart_hash'] = 'a1b2c3d4e5f6';

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER     => true,
					GTM4WP_OPTION_INTEGRATE_WCCUSTOMERDATA => true,
				)
			)
		);

		$this->assertContains( 'wc-cart-fragments', $result['scripts'], 'The cart-hash cookie is WooCommerce state like the other two.' );
	}

	public function test_cache_safe_mode_off_does_not_load_the_channel(): void {
		// The block is server-rendered in this configuration, so neither end is needed —
		// and GTM4WP must not add WooCommerce's cart-refresh request to a store that
		// would not otherwise make it.
		$this->stub_ordinary_page();

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER     => false,
					GTM4WP_OPTION_INTEGRATE_WCCUSTOMERDATA => true,
				)
			)
		);

		$this->assertNotContains( 'wc-cart-fragments', $result['scripts'] );
		$this->assertNotContains( 'gtm4wp-visitor-data', $result['scripts'] );
	}

	public function test_cache_safe_mode_without_a_customer_or_cart_feature_does_not_load_the_channel(): void {
		// Cache-safe mode on, but neither feature produces a block to deliver.
		$this->stub_ordinary_page();

		$result = $this->run_enqueue(
			$this->make_module(
				array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true,
				)
			)
		);

		$this->assertNotContains( 'wc-cart-fragments', $result['scripts'] );
		$this->assertNotContains( 'gtm4wp-visitor-data', $result['scripts'] );
	}
}
