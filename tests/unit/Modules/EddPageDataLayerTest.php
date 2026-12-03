<?php
/**
 * Unit tests for the Easy Digital Downloads PageDataLayer.
 *
 * @package GTM4WP
 */

namespace GTM4WP\Tests\unit\Modules;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use GTM4WP\Ecommerce\Helpers as EcommerceHelpers;
use GTM4WP\Frontend\DataLayer;
use GTM4WP\Frontend\ScriptTag;
use GTM4WP\Modules\EasyDigitalDownloads\DownloadData;
use GTM4WP\Modules\EasyDigitalDownloads\EasyDigitalDownloadsModule;
use GTM4WP\Modules\EasyDigitalDownloads\PageDataLayer;
use GTM4WP\Options\Options;
use GTM4WP\Tests\unit\TestCase;

require_once __DIR__ . '/edd-stubs.php';

/**
 * Covers the EDD page load data layer: customer/cart blocks, the server-side
 * view_item / view_cart / begin_checkout events and the success-page
 * purchase flow with its eligibility gauntlet, all asserted at the final
 * inline-script sink (hex-flag JSON encoding included).
 */
final class EddPageDataLayerTest extends TestCase {

	/**
	 * Captured wp_add_inline_script calls as handle/script pairs.
	 *
	 * @var array<int, array{handle: string, script: string}>
	 */
	private array $inline_scripts = array();

	/**
	 * Whether the stubbed gtm4wp-edd handle was already printed.
	 *
	 * @var bool
	 */
	private bool $tracker_done = false;

	protected function setUp(): void {
		parent::setUp();

		// TS-16 / UC-3: stubbed in this file's own setUp, and no more permissive
		// than the real function. WordPress encodes a term name with
		// _wp_specialchars() when it is saved, and wp_specialchars_decode() with
		// ENT_QUOTES reverses exactly those five entities and nothing else.
		Functions\when( 'wp_specialchars_decode' )->alias(
			static fn ( $value, $quote_style = ENT_NOQUOTES ) => str_replace(
				array( '&lt;', '&gt;', '&quot;', '&#039;', '&amp;' ),
				array( '<', '>', '"', "'", '&' ),
				(string) $value
			)
		);

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();

		Functions\when( 'wp_json_encode' )->alias(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			static fn ( $data, $flags = 0 ) => json_encode( $data, $flags )
		);

		Functions\when( 'wp_get_post_terms' )->justReturn( array() );
		Functions\when( 'yoast_get_primary_term_id' )->justReturn( false );
		Functions\when( 'get_term' )->justReturn( null );
		Functions\when( 'get_term_parents_list' )->justReturn( '' );
		Functions\when( 'sanitize_title' )->alias(
			static fn ( $title ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ), '-' ) )
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $value ) => trim( (string) $value ) );
		Functions\when( 'absint' )->alias( static fn ( $value ) => abs( (int) $value ) );

		// Page conditionals default to "none of these pages".
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'edd_is_success_page' )->justReturn( false );
		Functions\when( 'edd_is_checkout' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'edd_get_purchase_session' )->justReturn( false );
		Functions\when( 'post_password_required' )->justReturn( false );

		// The buyer viewing their own confirmation page is the default: EDD would
		// show them the receipt, so nothing is withheld. Individual tests override
		// this to false to exercise the leaked/shared-URL withholding (#219).
		// NOTE: the sibling withhold direction - `! function_exists(
		// 'edd_can_view_receipt' )` in add_success_page_data() - cannot be
		// exercised in-process: Brain Monkey defines a stubbed function
		// permanently, so once this stub exists the function does too. Documented
		// untestable leg (same status as the NOTE in PageVariablesModuleTest),
		// not a gap; the withhold-on-unreadable direction is the safe one.
		Functions\when( 'edd_can_view_receipt' )->justReturn( true );

		Functions\when( 'edd_get_currency' )->justReturn( 'USD' );
		Functions\when( 'edd_get_download_sku' )->justReturn( false );
		Functions\when( 'edd_get_order_meta' )->justReturn( '' );
		Functions\when( 'edd_get_payment_meta' )->justReturn( null );
		Functions\when( 'edd_get_download' )->alias(
			static fn ( $id ) => new \EDD_Download(
				array(
					'id'    => (int) $id,
					'name'  => 'My eBook',
					'price' => 9.99,
				)
			)
		);

		$this->inline_scripts = array();
		Functions\when( 'wp_add_inline_script' )->alias(
			function ( $handle, $script ) {
				$this->inline_scripts[] = array(
					'handle' => (string) $handle,
					'script' => (string) $script,
				);

				return true;
			}
		);

		// The tracker handle is enqueued and still pending unless a test says it was
		// printed already (#340). 'enqueued' stays true after printing, as in core.
		$this->tracker_done = false;
		Functions\when( 'wp_script_is' )->alias(
			fn ( $handle, $status = 'enqueued' ) => 'gtm4wp-edd' === $handle
				&& ( 'enqueued' === $status || ( 'done' === $status && $this->tracker_done ) )
		);

		// Isolate the request/queue state between tests (TS-7).
		unset( $_SERVER['HTTP_X_REQUESTED_WITH'], $_GET['payment_key'], $_GET['order'], $_GET['id'], $_COOKIE['gtm4wp_orderid_tracked'] );
		$GLOBALS['gtm4wp_additional_datalayer_pushes'] = array();
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_X_REQUESTED_WITH'], $_GET['payment_key'], $_GET['order'], $_GET['id'], $_COOKIE['gtm4wp_orderid_tracked'] );
		unset( $GLOBALS['gtm4wp_additional_datalayer_pushes'] );

		parent::tearDown();
	}

	/**
	 * Builds a PageDataLayer with the given stored options.
	 *
	 * @param array<string, mixed> $stored Stored option values.
	 * @return PageDataLayer
	 */
	private function make_page_datalayer( array $stored = array() ): PageDataLayer {
		Functions\when( 'get_option' )->justReturn( $stored );

		$options = new Options( ( new EasyDigitalDownloadsModule() )->defaults() );

		return new PageDataLayer( $options, new DownloadData( $options ), new DataLayer( $options ), new ScriptTag( $options ) );
	}

	/**
	 * Returns the concatenated captured inline scripts, optionally for one handle.
	 *
	 * @param string $handle Optional script handle filter.
	 * @return string
	 */
	private function inline_script_output( string $handle = '' ): string {
		$output = '';
		foreach ( $this->inline_scripts as $call ) {
			if ( '' === $handle || $call['handle'] === $handle ) {
				$output .= $call['script'];
			}
		}

		return $output;
	}

	/**
	 * Builds a stubbed complete order.
	 *
	 * @param array<string, mixed> $data Order data overrides.
	 * @return \EDD\Orders\Order
	 */
	private function make_order( array $data = array() ): \EDD\Orders\Order {
		return new \EDD\Orders\Order( $this->order_data( $data ) );
	}

	/**
	 * An order as EDD 3.7.1+ shapes it: it verifies its own receipt-link hash
	 * and only $signed_hash passes.
	 */
	private function make_order_verifying_receipt_hash( string $signed_hash, array $data = array() ): \EDD\Orders\Order_Verifying_Receipt_Hash {
		return new \EDD\Orders\Order_Verifying_Receipt_Hash( $this->order_data( $data ), $signed_hash );
	}

	private function order_data( array $data = array() ): array {
		return array_merge(
			array(
				'id'           => 77,
				'status'       => 'complete',
				'currency'     => 'USD',
				'tax'          => 2.0,
				'total'        => 38.0,
				'email'        => 'buyer@example.com',
				'customer_id'  => 0,
				'payment_key'  => 'pk_super_secret_key',
				'date_created' => gmdate( 'Y-m-d H:i:s' ),
				'items'        => array(
					new \EDD\Orders\Order_Item(
						array(
							'product_id' => 55,
							'quantity'   => 2,
							'tax'        => 2.0,
							'total'      => 38.0,
						)
					),
				),
			),
			$data
		);
	}

	/**
	 * #634 (RI-39): a null or object from an earlier compile-filter callback is
	 * reset instead of reaching the typed add_customer_data().
	 */
	public function test_add_datalayer_data_resets_a_non_array_from_an_earlier_callback(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$page_datalayer = $this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true ) );

		foreach ( array( null, new \stdClass() ) as $bad ) {
			$this->assertSame( $page_datalayer->add_datalayer_data( array() ), $page_datalayer->add_datalayer_data( $bad ) );
		}
	}

	public function test_ajax_requests_are_skipped(): void {
		$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		$page_datalayer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		);

		$this->assertSame( array( 'existing' => 1 ), $page_datalayer->add_datalayer_data( array( 'existing' => 1 ) ) );
	}

	/**
	 * An Android in-app browser's X-Requested-With (the app's package name) is
	 * not AJAX, so the data layer is still built (#477).
	 */
	public function test_android_in_app_browser_requests_are_not_skipped(): void {
		$_SERVER['HTTP_X_REQUESTED_WITH'] = 'com.facebook.katana';
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'edd_get_customer_by' )->justReturn(
			new \EDD_Customer(
				array(
					'name'           => 'Jane Doe',
					'email'          => 'jane@example.com',
					'purchase_count' => 4,
					'purchase_value' => 100.5,
				)
			)
		);

		$data = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->add_datalayer_data( array( 'existing' => 1 ) );

		$this->assertSame( 4, $data['customerTotalOrders'] );
	}

	public function test_customer_data_is_added_only_when_enabled(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'edd_get_customer_by' )->justReturn(
			new \EDD_Customer(
				array(
					'name'           => 'Jane Doe',
					'email'          => 'jane@example.com',
					'purchase_count' => 4,
					'purchase_value' => 100.5,
				)
			)
		);

		$enabled = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertSame( 4, $enabled['customerTotalOrders'] );
		$this->assertSame( 100.5, $enabled['customerTotalOrderValue'] );
		$this->assertSame( 'Jane', $enabled['customerFirstName'] );
		$this->assertSame( 'Doe', $enabled['customerLastName'] );
		$this->assertSame( 'jane@example.com', $enabled['customerEmail'] );
		$this->assertSame( hash( 'sha256', 'jane@example.com' ), $enabled['customerEmailHash'] );

		$disabled = $this->make_page_datalayer()->add_datalayer_data( array() );
		$this->assertArrayNotHasKey( 'customerEmail', $disabled );
	}

	/**
	 * A logged-in customer with one download in the cart.
	 *
	 * @return void
	 */
	private function arrange_customer_with_cart(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'edd_get_customer_by' )->justReturn(
			new \EDD_Customer(
				array(
					'name'           => 'Jane Doe',
					'email'          => 'jane@example.com',
					'purchase_count' => 4,
					'purchase_value' => 100.5,
				)
			)
		);
		Functions\when( 'edd_get_cart_subtotal' )->justReturn( 9.99 );
		Functions\when( 'edd_get_cart_total' )->justReturn( 9.99 );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);
	}

	public function test_cache_safe_mode_keeps_customer_and_cart_out_of_the_page_html(): void {
		$this->arrange_customer_with_cart();
		$both = array(
			GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA    => true,
			GTM4WP_OPTION_INTEGRATE_EDDINCLUDECARTINDL => true,
		);

		$rendered = $this->make_page_datalayer( $both )->add_datalayer_data( array() );
		$this->assertSame( 'jane@example.com', $rendered['customerEmail'], 'Without cache-safe mode the page keeps rendering the customer.' );
		$this->assertCount( 1, $rendered['cartContent']['items'] );

		$cache_safe = $this->make_page_datalayer( $both + array( GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true ) )->add_datalayer_data( array() );
		$this->assertSame( array(), preg_grep( '/^customer/', array_keys( $cache_safe ) ), 'Visitor-specific data must not be baked into cacheable HTML.' );
		$this->assertArrayNotHasKey( 'cartContent', $cache_safe );
	}

	public function test_visitor_cart_block_carries_exactly_what_the_page_html_shows(): void {
		$this->arrange_customer_with_cart();
		$both = array(
			GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA    => true,
			GTM4WP_OPTION_INTEGRATE_EDDINCLUDECARTINDL => true,
		);

		$rendered = $this->make_page_datalayer( $both )->add_datalayer_data( array() );
		$block    = $this->make_page_datalayer( $both + array( GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true ) )->visitor_cart_datalayer();

		// RI-11 parity: the same keys and values, split per family, nothing more.
		$customer_keys = array_flip( preg_grep( '/^customer/', array_keys( $rendered ) ) );
		$this->assertSame( array_intersect_key( $rendered, $customer_keys ), $block['customer'] );
		$this->assertSame( array( 'cartContent' => $rendered['cartContent'] ), $block['cart'] );
		$this->assertSame( array( 'customer', 'cart' ), array_keys( $block ) );
	}

	public function test_visitor_cart_block_has_no_customer_part_for_a_logged_out_visitor(): void {
		$this->arrange_customer_with_cart();
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$block = $this->make_page_datalayer(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA    => true,
				GTM4WP_OPTION_INTEGRATE_EDDINCLUDECARTINDL => true,
			)
		)->visitor_cart_datalayer();

		$this->assertArrayNotHasKey( 'customer', $block );
		$this->assertCount( 1, $block['cart']['cartContent']['items'] );
	}

	public function test_visitor_cart_block_delivers_an_empty_cart_rather_than_omitting_it(): void {
		Functions\when( 'edd_get_cart_subtotal' )->justReturn( 0.0 );
		Functions\when( 'edd_get_cart_total' )->justReturn( 0.0 );
		Functions\when( 'edd_get_cart_content_details' )->justReturn( array() );

		$block = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDINCLUDECARTINDL => true )
		)->visitor_cart_datalayer();

		$this->assertSame( array(), $block['cart']['cartContent']['items'], '"Now empty" is the signal after the last remove.' );
		$this->assertArrayNotHasKey( 'customer', $block );
	}

	public function test_visitor_cart_block_is_empty_when_both_features_are_off(): void {
		$this->arrange_customer_with_cart();

		$this->assertSame( array(), $this->make_page_datalayer()->visitor_cart_datalayer() );
	}

	public function test_cart_content_lists_items_and_respects_the_exclusion_filter(): void {
		Functions\when( 'edd_get_cart_subtotal' )->justReturn( 30.0 );
		Functions\when( 'edd_get_cart_total' )->justReturn( 33.0 );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
				array(
					'id'       => 66,
					'quantity' => 1,
					'price'    => 23.01,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		// Exclude the second line through the public cart item filter.
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_EDD_CART_ITEM )
			->twice()
			->andReturnUsing( static fn ( $include_item, $cart_item ) => 66 !== $cart_item['id'] );

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDINCLUDECARTINDL => true )
		)->add_datalayer_data( array() );

		$this->assertSame( 30.0, $data_layer['cartContent']['totals']['subtotal'] );
		$this->assertSame( 33.0, $data_layer['cartContent']['totals']['total'] );
		$this->assertCount( 1, $data_layer['cartContent']['items'] );
		$this->assertArrayNotHasKey( 'internal_id', $data_layer['cartContent']['items'][0] );
	}

	/**
	 * #522: a password-protected download reports no view_item and no product
	 * data until the password is entered (as #400 for posts, #407 for WC).
	 */
	public function test_a_password_protected_download_reports_nothing_before_the_password(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => 'download' === $type );
		Functions\when( 'get_the_ID' )->justReturn( 55 );
		Functions\when( 'post_password_required' )->alias( static fn ( $post ) => 55 === $post );

		$data_layer = $this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'productType', $data_layer );
		$this->assertStringNotContainsString( '"event":"view_item"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
	}

	public function test_view_item_fires_on_the_download_page(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => 'download' === $type );
		Functions\when( 'get_the_ID' )->justReturn( 55 );

		$data_layer = $this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertSame( 'default', $data_layer['productType'] );
		$this->assertSame( 0, $data_layer['productHasVariablePrices'] );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertStringContainsString( '"event":"view_item"', $pushed );
		$this->assertStringContainsString( '"value":9.99', $pushed );
		$this->assertStringContainsString( '"item_name":"My eBook"', $pushed );
		$this->assertStringNotContainsString( 'internal_id', $pushed, 'The internal id must never reach the data layer.' );

		$this->assertStringNotContainsString(
			'gtm4wp_edd_variable_view_item',
			$this->inline_script_output( 'gtm4wp-edd' ),
			'A single-price download must not arm the view_item re-fire listener.'
		);

		$this->assertStringNotContainsString(
			EcommerceHelpers::LIST_ATTRIBUTION_JS_WRAPPER,
			$pushed,
			'With list attribution off (default) the push stays exactly the plain form.'
		);
	}

	/**
	 * The EDD sibling of the WooCommerce sink case: a stored `&amp;` in a
	 * download category is decoded on the way to the item and the raw `&`
	 * that produces reaches the inline script hex-encoded - both directions,
	 * so the decode cannot become a break-out (T96a, TS-11 corollary: feed
	 * the stored form at the source, assert the raw form at the sink).
	 */
	public function test_decoded_download_category_is_still_hex_encoded_in_the_script(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => 'download' === $type );
		Functions\when( 'get_the_ID' )->justReturn( 55 );
		Functions\when( 'wp_get_post_terms' )->justReturn(
			array( (object) array( 'name' => 'Shirts &amp; Ties', 'term_id' => 5 ) ) // phpcs:ignore
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );

		// TC-2: the expectation is produced by the same encoder the source uses.
		$expected = wp_json_encode( 'Shirts & Ties', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS );

		$this->assertStringContainsString( (string) $expected, $pushed, 'The decoded category must reach the script hex-encoded.' );
		$this->assertStringNotContainsString( 'Shirts & Ties', $pushed, 'A raw ampersand must never reach the script body.' );
		$this->assertStringNotContainsString( 'Shirts &amp; Ties', $pushed, 'And the stored entity must not survive to the data layer either.' );
	}

	public function test_view_item_push_is_wrapped_for_client_side_list_attribution(): void {
		// #405: a download page is full-page cacheable, so the list the
		// visitor came from is merged in the browser - the wrapped push stays
		// identical for every visitor and carries the download id the cookie
		// is keyed by.
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => 'download' === $type );
		Functions\when( 'get_the_ID' )->justReturn( 55 );

		$this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDLISTATTRIBUTION => true )
		)->add_datalayer_data( array() );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertStringContainsString( '"event":"view_item"', $pushed );
		$this->assertStringContainsString(
			'(window.' . EcommerceHelpers::LIST_ATTRIBUTION_JS_WRAPPER . '||function(d){return d;})(',
			$pushed,
			'The push is wrapped in the client-side enrichment helper, with an identity fallback.'
		);
		$this->assertStringContainsString(
			',55));',
			$pushed,
			'The wrapper receives the download id the list attribution cookie is keyed by.'
		);
	}

	public function test_variable_price_download_arms_the_view_item_refire(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => 'download' === $type );
		Functions\when( 'get_the_ID' )->justReturn( 55 );
		Functions\when( 'edd_get_lowest_price_option' )->justReturn( 5.0 );
		Functions\when( 'edd_get_download' )->alias(
			static fn ( $id ) => new \EDD_Download(
				array(
					'id'                  => (int) $id,
					'name'                => 'My eBook',
					'price'               => 9.99,
					'has_variable_prices' => true,
				)
			)
		);

		$data_layer = $this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertSame( 1, $data_layer['productHasVariablePrices'] );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertStringContainsString( '"event":"view_item"', $pushed );
		$this->assertStringContainsString( '"value":5', $pushed, 'The lowest price option is reported before the buyer picks one.' );

		$this->assertStringContainsString(
			'window.gtm4wp_edd_variable_view_item = true;',
			$this->inline_script_output( 'gtm4wp-edd' ),
			'A variable-priced download page must arm the client-side view_item re-fire.'
		);
	}

	public function test_view_cart_fires_on_the_cart_shortcode_page(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '[download_cart]' ) );
		Functions\when( 'has_shortcode' )->alias(
			static fn ( $content, $shortcode ) => str_contains( (string) $content, '[' . $shortcode . ']' )
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 2,
					'price'    => 19.98,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertStringContainsString( '"event":"view_cart"', $pushed );
		$this->assertStringContainsString( '"value":19.98', $pushed );
	}

	/**
	 * #518: the cart page carries the visitor's own cart in its HTML, so it stays
	 * out of output-buffer page caches. Separate process: DONOTCACHEPAGE is a constant.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_cart_page_with_a_view_cart_stays_out_of_page_caches(): void {
		$this->stub_cart_shortcode_page(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringContainsString( '"event":"view_cart"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	/**
	 * #518 guard: an empty cart prints no cart, so the page stays cacheable.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_an_empty_cart_page_stays_cacheable(): void {
		$this->stub_cart_shortcode_page( array() );

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringNotContainsString( '"event":"view_cart"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	/**
	 * Stubs a page carrying the [download_cart] shortcode with the given cart lines.
	 *
	 * @param array<int, array<string, mixed>> $lines EDD cart content details.
	 */
	private function stub_cart_shortcode_page( array $lines ): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '[download_cart]' ) );
		Functions\when( 'has_shortcode' )->alias(
			static fn ( $content, $shortcode ) => str_contains( (string) $content, '[' . $shortcode . ']' )
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn( $lines );
	}

	/**
	 * #515: a site filter returning a non-numeric price must not fatal the cart
	 * page; the line counts as 0.
	 */
	public function test_a_non_numeric_filtered_price_does_not_break_the_cart_page(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '[download_cart]' ) );
		Functions\when( 'has_shortcode' )->alias(
			static fn ( $content, $shortcode ) => str_contains( (string) $content, '[' . $shortcode . ']' )
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 2,
					'price'    => 19.98,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )->andReturnUsing( static fn ( $item ) => array( 'price' => 'call for price' ) + $item );

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringContainsString( '"value":0', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
	}

	/**
	 * #594: view_item `value` is a number even when a filter drops the price
	 * or makes it text.
	 */
	public function test_view_item_value_is_a_number_whatever_the_filter_does_to_the_price(): void {
		$price = null;
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )->andReturnUsing(
			static function ( $item ) use ( &$price ) {
				unset( $item['price'] );
				return null === $price ? $item : array( 'price' => $price ) + $item;
			}
		);
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => 'download' === $type );
		Functions\when( 'get_the_ID' )->justReturn( 55 );

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $errno, string $errstr ): bool {
				throw new \ErrorException( $errstr, 0, $errno ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);

		try {
			foreach ( array( array( null, '0' ), array( '12,50', '0' ), array( '12.5', '12.5' ) ) as list( $price, $expected ) ) {
				$this->inline_scripts = array();
				$this->make_page_datalayer()->add_datalayer_data( array() );

				$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
				$this->assertStringContainsString( '"event":"view_item"', $pushed );
				$this->assertStringContainsString( '"value":' . $expected . ',', $pushed, var_export( $price, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			}
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * #529: an item filter returning a truthy non-array drops the line on the
	 * cart page and the view_item on the download page instead of stopping them.
	 */
	public function test_an_item_filter_returning_a_non_array_drops_the_item(): void {
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )->andReturn( 'dropped' );

		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '[download_cart]' ) );
		Functions\when( 'has_shortcode' )->alias(
			static fn ( $content, $shortcode ) => str_contains( (string) $content, '[' . $shortcode . ']' )
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );
		$this->assertStringNotContainsString( '"event":"view_cart"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );

		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => 'download' === $type );
		Functions\when( 'get_the_ID' )->justReturn( 55 );
		$this->inline_scripts = array();

		$this->make_page_datalayer()->add_datalayer_data( array() );
		$this->assertStringNotContainsString( '"event":"view_item"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
	}

	public function test_view_cart_fires_on_the_full_cart_block_page(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '<!-- wp:edd/cart {"mini":false} /-->' ) );
		Functions\when( 'has_shortcode' )->justReturn( false );
		Functions\when( 'has_block' )->alias(
			static fn ( $block, $content ) => str_contains( (string) $content, 'wp:' . $block )
		);
		// The full cart block sits nested in a group to exercise the
		// recursive walk; mini is explicitly disabled.
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'core/group',
					'attrs'       => array(),
					'innerBlocks' => array(
						array(
							'blockName'   => 'edd/cart',
							'attrs'       => array( 'mini' => false ),
							'innerBlocks' => array(),
						),
					),
				),
			)
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 2,
					'price'    => 19.98,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertStringContainsString( '"event":"view_cart"', $pushed );
	}

	public function test_mini_cart_block_does_not_mark_a_cart_page(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '<!-- wp:edd/cart /-->' ) );
		Functions\when( 'has_shortcode' )->justReturn( false );
		Functions\when( 'has_block' )->alias(
			static fn ( $block, $content ) => str_contains( (string) $content, 'wp:' . $block )
		);
		// A bare edd/cart block defaults to mini=true (icon + total link, no
		// cart rows), so it must not fire view_cart.
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'edd/cart',
					'attrs'       => array(),
					'innerBlocks' => array(),
				),
			)
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringNotContainsString(
			'"event":"view_cart"',
			$this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' )
		);
	}

	public function test_begin_checkout_encodes_hostile_product_names_at_the_script_sink(): void {
		Functions\when( 'edd_is_checkout' )->justReturn( true );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);
		// A hostile download title trying to break out of the inline script.
		Functions\when( 'edd_get_download' )->alias(
			static fn ( $id ) => new \EDD_Download(
				array(
					'id'    => (int) $id,
					'name'  => '</script><script>alert(1)</script>"&\'',
					'price' => 9.99,
				)
			)
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$pushed   = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$checkout = $this->inline_script_output( 'gtm4wp-edd' );

		$this->assertStringContainsString( '"event":"begin_checkout"', $pushed );
		$this->assertStringContainsString( 'window.gtm4wp_checkout_products', $checkout );

		// Both directions (TS-2): the hex-encoded form is present AND no raw
		// break-out sequence survives, on both inline-script sinks. The expected
		// encoded forms are built with the same encoder + flags the source uses
		// (TC-2), never hand-typed.
		// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- plain PHP encoder on purpose: builds the expectation independent of the wp_json_encode stub.
		$encoded_lt   = trim( (string) json_encode( '<', JSON_HEX_TAG ), '"' );
		$encoded_quot = trim( (string) json_encode( '"', JSON_HEX_QUOT ), '"' );
		$encoded_amp  = trim( (string) json_encode( '&', JSON_HEX_AMP ), '"' );
		$encoded_apos = trim( (string) json_encode( "'", JSON_HEX_APOS ), '"' );
		// phpcs:enable WordPress.WP.AlternativeFunctions.json_encode_json_encode

		foreach ( array( $pushed, $checkout ) as $script_sink ) {
			$this->assertStringContainsString( $encoded_lt, $script_sink );
			$this->assertStringContainsString( $encoded_quot, $script_sink );
			$this->assertStringContainsString( $encoded_amp, $script_sink );
			$this->assertStringContainsString( $encoded_apos, $script_sink );
			$this->assertStringNotContainsString( '</script', $script_sink );
			$this->assertStringNotContainsString( '<script', $script_sink );
			$this->assertStringNotContainsString( '"&\'', $script_sink );
		}
	}

	public function test_success_page_fires_the_guarded_purchase_and_flags_the_order(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';

		$order = $this->make_order();
		Functions\expect( 'edd_get_order_by' )
			->once()
			->with( 'payment_key', 'pk_super_secret_key' )
			->andReturn( $order );
		Functions\expect( 'edd_update_order_meta' )
			->once()
			->with( 77, EcommerceHelpers::ORDER_TRACKED_META, 1 );

		$data_layer = $this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertTrue( $data_layer['new_customer'] );
		$this->assertSame( 'new', $data_layer['customer_type'], 'GA4 reads customer_type alongside the Google Ads new_customer boolean.' );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertStringContainsString( '"event":"purchase"', $pushed );
		$this->assertStringContainsString( '"transaction_id":"77"', $pushed );
		$this->assertStringContainsString( 'gtm4wp_orderid_tracked', $pushed, 'The browser-side dedupe guard must wrap the purchase push.' );
		$this->assertStringContainsString( '"77" == gtm4wp_orderid_tracked', $pushed );
	}

	/**
	 * #512: shop staff opening another buyer's receipt (EDD's "View Receipt")
	 * get the order data but no purchase and no tracked flag, or the buyer's
	 * own purchase would be lost. The buyer (order user, or the order in their
	 * purchase session) still gets it, admin rights or not.
	 */
	public function test_staff_viewing_another_buyers_receipt_fire_no_purchase(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order( array( 'user_id' => 5 ) ) );
		Functions\when( 'current_user_can' )->alias( static fn ( $cap ) => 'edit_shop_payments' === $cap );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		$writes = array();
		Functions\when( 'edd_update_order_meta' )->alias(
			static function ( $order_id, $key ) use ( &$writes ) {
				$writes[] = $key;
			}
		);

		$data_layer = $this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true ) )->add_datalayer_data( array() );

		$this->assertArrayHasKey( 'orderData', $data_layer );
		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
		$this->assertSame( array(), $writes );

		foreach ( array(
			'the order user'     => 5,
			'the session holder' => 9,
		) as $label => $current_user ) {
			$this->inline_scripts = array();
			Functions\when( 'get_current_user_id' )->justReturn( $current_user );
			Functions\when( 'edd_get_purchase_session' )->justReturn( 9 === $current_user ? array( 'purchase_key' => 'pk_super_secret_key' ) : false );

			$this->make_page_datalayer()->add_datalayer_data( array() );

			$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ), $label );
		}
	}

	/**
	 * #514 (the #412 sibling): an unprintable purchase does not flag the order.
	 */
	public function test_an_unprintable_purchase_does_not_flag_the_order(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );

		// One expectation reading the current case: a second expectApplied() on the
		// same filter would never be reached, Mockery answers with the first.
		$filter = null;
		$calls  = 0;
		Filters\expectApplied( GTM4WP_WPFILTER_EDD_PURCHASE_DATALAYER )->andReturnUsing(
			static function ( $dl ) use ( &$filter, &$calls ) {
				++$calls;
				return $filter( $dl );
			}
		);

		foreach ( array(
			'unencodable'       => static fn ( $dl ) => array( 'value' => NAN ) + $dl,
			'no event'          => static fn ( $dl ) => array_diff_key( $dl, array( 'event' => 1 ) ),
			// #530: the event is tested, never cast; #529: a non-array payload.
			'object event'      => static fn ( $dl ) => array( 'event' => new \stdClass() ) + $dl,
			'array event'       => static fn ( $dl ) => array( 'event' => array( 'purchase' ) ) + $dl,
			'int event'         => static fn ( $dl ) => array( 'event' => 7 ) + $dl,
			'non-array payload' => static fn ( $dl ) => false,
		) as $label => $filter ) {
			$writes = array();
			Functions\when( 'edd_update_order_meta' )->alias(
				static function ( $order_id, $key ) use ( &$writes ) {
					$writes[] = $key;
				}
			);
			$this->inline_scripts = array();
			$before               = $calls;

			$this->make_page_datalayer()->add_datalayer_data( array() );

			$this->assertSame( $before + 1, $calls, $label . ': precondition, the purchase was built.' );
			$this->assertNotContains( EcommerceHelpers::ORDER_TRACKED_META, $writes, $label );
			$this->assertStringNotContainsString( 'gtm4wp_orderid_tracked', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ), $label . ': no browser guard either.' );
			$this->assertStringNotContainsString( '"transaction_id"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ), $label . ': nothing printed.' );
		}
	}

	/**
	 * #597: the buyer signals ride only a purchase that is really queued, so a
	 * refused push leaves none on an ordinary (cacheable) page.
	 */
	public function test_a_refused_missed_purchase_leaves_no_buyer_signals(): void {
		$drop = true;
		Filters\expectApplied( GTM4WP_WPFILTER_EDD_PURCHASE_DATALAYER )->andReturnUsing(
			static function ( $dl ) use ( &$drop ) {
				return $drop ? array_diff_key( $dl, array( 'event' => 1 ) ) : $dl;
			}
		);
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_super_secret_key' ) );
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		foreach ( array( true, false ) as $drop ) {
			$this->inline_scripts = array();

			$data_layer = $this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true ) )
				->add_datalayer_data( array() );
			$pushed     = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );

			if ( $drop ) {
				$this->assertStringNotContainsString( '"transaction_id"', $pushed, 'Precondition: nothing printed.' );
				$this->assertArrayNotHasKey( 'new_customer', $data_layer );
				$this->assertArrayNotHasKey( 'customer_type', $data_layer );
			} else {
				$this->assertStringContainsString( '"event":"purchase"', $pushed );
				$this->assertTrue( $data_layer['new_customer'], 'A queued purchase still carries the signals.' );
				$this->assertSame( 'new', $data_layer['customer_type'] );
			}
		}
	}

	/**
	 * #471: the confirmation page counts a pending order (the default status list
	 * includes pending for an offline or redirect gateway), unlike the page fallback.
	 */
	public function test_success_page_reports_a_pending_order_under_the_default_statuses(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order( array( 'status' => 'pending' ) ) );
		Functions\expect( 'edd_update_order_meta' )
			->once()
			->with( 77, EcommerceHelpers::ORDER_TRACKED_META, 1 );

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
	}

	/**
	 * Parity with WooCommerce: the purchase is cleared first, inside the dedupe
	 * guard, so a skipped repeat clears nothing.
	 */
	public function test_purchase_is_cleared_inside_the_dedupe_guard_only_when_enabled(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		$this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDCLEARECOMMERCEDL => true ) )->add_datalayer_data( array() );
		$on = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );

		$guard = strpos( $on, 'gtm4wp_orderid_tracked' );
		$clear = strpos( $on, '{"ecommerce":null}' );
		$event = strpos( $on, '"event":"purchase"' );
		$this->assertNotFalse( $guard, 'Precondition: the guard is emitted by default.' );
		$this->assertNotFalse( $event, 'Precondition: the purchase was rendered.' );
		$this->assertNotFalse( $clear, 'The clearing push must be printed.' );
		$this->assertGreaterThan( $guard, $clear, 'The clearing push must be inside the guard.' );
		$this->assertLessThan( $event, $clear, 'The clearing push must come first.' );

		$this->inline_scripts = array();
		$this->make_page_datalayer()->add_datalayer_data( array() );
		$off = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );

		$this->assertStringContainsString( '"event":"purchase"', $off, 'Precondition.' );
		$this->assertStringNotContainsString( '"ecommerce":null', $off );
	}

	public function test_reliable_purchase_tracking_delivers_a_missed_purchase_from_the_session(): void {
		// Any regular page: no success-page, checkout or download conditions.
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_super_secret_key' ) );

		Functions\expect( 'edd_get_order_by' )
			->once()
			->with( 'payment_key', 'pk_super_secret_key' )
			->andReturn( $this->make_order() );
		Functions\expect( 'edd_update_order_meta' )
			->once()
			->with( 77, EcommerceHelpers::ORDER_TRACKED_META, 1 );

		$data_layer = $this->make_page_datalayer(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true,
				GTM4WP_OPTION_INTEGRATE_EDDORDERDATA      => true,
			)
		)->add_datalayer_data( array() );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertStringContainsString( '"event":"purchase"', $pushed );
		$this->assertArrayNotHasKey(
			'orderData',
			$data_layer,
			'The raw order data block stays exclusive to the confirmation page even with the order-data option on.'
		);
	}

	/**
	 * #541: a missed purchase printed on an ordinary page keeps that page out
	 * of output-buffer page caches. Separate process: DONOTCACHEPAGE is a constant.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_missed_purchase_keeps_the_page_out_of_page_caches(): void {
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_super_secret_key' ) );
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		$this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true ) )->add_datalayer_data( array() );

		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	/**
	 * #541 guard: nothing printed (a pending order) leaves the page cacheable.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_page_without_a_missed_purchase_stays_cacheable(): void {
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_super_secret_key' ) );
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order( array( 'status' => 'pending' ) ) );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		$this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true ) )->add_datalayer_data( array() );

		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	/**
	 * #471: the page lane runs when the buyer did NOT reach the confirmation
	 * page, so a pending order (an abandoned PayPal redirect) is not a
	 * purchase there, even though the default status list includes pending.
	 * It is reported on a later page view once the gateway completes it.
	 */
	public function test_the_page_fallback_does_not_report_a_pending_order(): void {
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_super_secret_key' ) );
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order( array( 'status' => 'pending' ) ) );
		$writes = array();
		Functions\when( 'edd_update_order_meta' )->alias(
			static function ( $order_id, $key ) use ( &$writes ) {
				$writes[] = $key;
			}
		);

		$this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true ) )->add_datalayer_data( array() );

		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
		$this->assertSame( array(), $writes );

		// Control: completed by the gateway, the same session order is reported.
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order( array( 'status' => 'complete' ) ) );
		$this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true ) )->add_datalayer_data( array() );
		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' ) );
	}

	public function test_reliable_purchase_tracking_stays_inert_when_disabled_or_unsafe(): void {
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_super_secret_key' ) );
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		// Off by default.
		$this->make_page_datalayer()->add_datalayer_data( array() );
		$this->assertStringNotContainsString(
			'"event":"purchase"',
			$this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' )
		);

		// Cache-safe mode: a visitor-specific purchase must not be baked into
		// cacheable HTML; it rides the session endpoint instead
		// (EddReliablePurchaseTest).
		$this->inline_scripts = array();
		$this->make_page_datalayer(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true,
				GTM4WP_OPTION_CACHE_SAFE_DATALAYER        => true,
			)
		)->add_datalayer_data( array() );
		$this->assertStringNotContainsString(
			'"event":"purchase"',
			$this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' )
		);

		// Without the server-side tracked flag the event would repeat on
		// every page view, so the fallback disarms itself.
		$this->inline_scripts = array();
		$this->make_page_datalayer(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true,
				GTM4WP_OPTION_INTEGRATE_EDDNOORDERTRACKEDFLAG => true,
			)
		)->add_datalayer_data( array() );
		$this->assertStringNotContainsString(
			'"event":"purchase"',
			$this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' )
		);
	}

	/**
	 * No tracker handle means no reader: neither an inline script nor a footer
	 * block (the WooCommerce sibling's case, T137b).
	 */
	public function test_tracker_globals_are_dropped_when_the_tracker_is_not_enqueued(): void {
		Functions\when( 'edd_is_checkout' )->justReturn( true );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);
		Functions\when( 'wp_script_is' )->justReturn( false );

		$page_datalayer = $this->make_page_datalayer();
		$page_datalayer->add_datalayer_data( array() );

		$this->assertSame( '', $this->inline_script_output( 'gtm4wp-edd' ) );
		$this->assertFalse( has_action( 'wp_footer', array( $page_datalayer, 'print_deferred_js' ) ) );
	}

	/**
	 * #340: a site can filter the EDD tracker into the <head>, where it is printed
	 * at wp_head 9, before this runs at 10. Core's wp_add_inline_script() still
	 * returns true for the printed handle, so the globals must go to the footer
	 * through the explicit 'done' check, once, still hex-encoded.
	 */
	public function test_tracker_globals_go_to_the_footer_when_the_handle_is_already_printed(): void {
		Functions\when( 'edd_is_checkout' )->justReturn( true );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);
		Functions\when( 'edd_get_download' )->alias(
			static fn ( $id ) => new \EDD_Download(
				array(
					'id'    => (int) $id,
					'name'  => 'Poster</script>',
					'price' => 9.99,
				)
			)
		);
		Functions\when( 'wp_kses' )->alias( static fn ( $content ) => str_replace( '&', '&amp;', (string) $content ) );
		Functions\when( 'current_theme_supports' )->justReturn( true );

		$this->tracker_done = true;

		$page_datalayer = $this->make_page_datalayer();
		$page_datalayer->add_datalayer_data( array() );

		$this->assertSame( '', $this->inline_script_output( 'gtm4wp-edd' ), 'A printed handle must not be given an inline script.' );
		$this->assertSame( 5, has_action( 'wp_footer', array( $page_datalayer, 'print_deferred_js' ) ) );

		ob_start();
		$page_datalayer->print_deferred_js();
		$printed = ob_get_clean();

		$this->assertStringContainsString( 'window.gtm4wp_checkout_products', $printed );
		$this->assertStringContainsString( 'window.gtm4wp_checkout_value', $printed );
		$this->assertStringContainsString( '</script>', $printed );
		$this->assertStringNotContainsString( 'Poster</script>', $printed, 'JSON_HEX_TAG on the fallback sink too.' );

		ob_start();
		$page_datalayer->print_deferred_js();
		$this->assertSame( '', ob_get_clean(), 'Printed exactly once.' );
	}

	public function test_tracker_globals_attach_inline_while_the_handle_is_pending(): void {
		Functions\when( 'edd_is_checkout' )->justReturn( true );
		Functions\when( 'edd_get_cart_content_details' )->justReturn( array() );

		$page_datalayer = $this->make_page_datalayer();
		$page_datalayer->add_datalayer_data( array() );

		$this->assertStringContainsString( 'window.gtm4wp_checkout_products', $this->inline_script_output( 'gtm4wp-edd' ) );
		$this->assertFalse( has_action( 'wp_footer', array( $page_datalayer, 'print_deferred_js' ) ) );
	}

	/**
	 * #339 kept the finite output byte-identical to the old `(float)` print: an
	 * imprecise sum stays `0.15`, never `null` nor `0.15000000000000002` (T127).
	 */
	public function test_checkout_value_prints_a_finite_total_as_before(): void {
		Functions\when( 'edd_is_checkout' )->justReturn( true );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 3,
					'price'    => 0.05,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )
			->andReturnUsing(
				static function ( $item ) {
					$item['price'] = 0.05;
					return $item;
				}
			);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringContainsString( 'window.gtm4wp_checkout_value    = 0.15;', $this->inline_script_output( 'gtm4wp-edd' ) );
	}

	/**
	 * #339: EDD's own price sanitizer keeps a 309-digit price as 1e308, and
	 * price * quantity overflows to INF, which PHP prints as an undeclared JS
	 * identifier. It must print `null`.
	 */
	public function test_checkout_value_is_null_when_the_total_is_not_finite(): void {
		Functions\when( 'edd_is_checkout' )->justReturn( true );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 2,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )
			->andReturnUsing(
				static function ( $item ) {
					$item['price'] = 1.0E+308;
					return $item;
				}
			);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$checkout = $this->inline_script_output( 'gtm4wp-edd' );
		$this->assertStringContainsString( 'window.gtm4wp_checkout_value    = null;', $checkout );
		$this->assertStringNotContainsString( 'INF', $checkout );
	}

	/**
	 * T40's EDD call site: the encode-failure guard is pinned at
	 * ScriptTag::json_literal() itself, but this checkout sink is the one EDD
	 * sink third-party code can poison, because every item passes the public
	 * item-with-source filter. An unencodable value must cost the value, not
	 * the block: `= null;`, never `= ;` (a SyntaxError that would take the
	 * checkout globals and their reader down with it).
	 */
	public function test_checkout_products_fall_back_to_null_when_an_item_cannot_be_encoded(): void {
		Functions\when( 'edd_is_checkout' )->justReturn( true );
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		// A third-party filter callback can hand back any PHP value. NAN is the
		// faithful unencodable trigger: real wp_json_encode() repairs bad UTF-8
		// but returns false for NAN (see ScriptTagTest's json_literal cases).
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )
			->andReturnUsing(
				static function ( $item ) {
					$item['broken'] = NAN;
					return $item;
				}
			);

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$checkout = $this->inline_script_output( 'gtm4wp-edd' );
		$this->assertStringContainsString( 'window.gtm4wp_checkout_products = null;', $checkout, 'The guard costs the value, not the block.' );
		$this->assertStringNotContainsString( 'gtm4wp_checkout_products = ;', $checkout, 'An empty literal is a SyntaxError that kills the whole inline block.' );
		$this->assertStringContainsString( 'window.gtm4wp_checkout_value', $checkout, 'The sibling global survives the broken one.' );
	}

	/**
	 * T51's EDD counterpart: the confirmation-page render and the reliable
	 * fallback both funnel into add_purchase_for_order(), and only the
	 * `! $is_success_page` leg keeps them exclusive within one request - the
	 * server-side tracked-meta guard cannot help here, because within a single
	 * render the fallback would re-resolve the order before any meta write is
	 * visible to a stubbed (or object-cached) reader. Deleting that leg left
	 * the whole suite green, so this pins it: the confirmation page with the
	 * reliable option on emits exactly one purchase and one tracked flag.
	 */
	public function test_success_page_render_keeps_the_reliable_fallback_quiet(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';

		// The buyer's purchase session is still live (EDD keeps it after
		// checkout), so an unguarded fallback would resolve the same order.
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_super_secret_key' ) );
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );

		Functions\expect( 'edd_update_order_meta' )
			->once()
			->with( 77, EcommerceHelpers::ORDER_TRACKED_META, 1 );

		$this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDTRACKONANYPAGE => true )
		)->add_datalayer_data( array() );

		$pushed = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );
		$this->assertSame( 1, substr_count( $pushed, '"event":"purchase"' ), 'The confirmation page must deliver the purchase exactly once; the fallback stays quiet on the same request.' );
	}

	public function test_success_page_resolves_the_order_from_the_purchase_session(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		Functions\when( 'edd_get_purchase_session' )->justReturn( array( 'purchase_key' => 'pk_from_session' ) );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		Functions\expect( 'edd_get_order_by' )
			->once()
			->with( 'payment_key', 'pk_from_session' )
			->andReturn( $this->make_order() );

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	public function test_success_page_without_any_payment_key_stays_silent(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		Functions\when( 'edd_get_purchase_session' )->justReturn( false );
		Functions\expect( 'edd_get_order_by' )->never();

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	/**
	 * #529: an order-data filter returning a non-array leaves orderData out.
	 */
	public function test_a_non_array_order_data_filter_return_leaves_order_data_out(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_EDD_ORDER_DATA )->andReturn( false );

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'orderData', $data_layer );
		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	public function test_untrackable_status_skips_the_purchase_but_keeps_order_data(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order( array( 'status' => 'failed' ) ) );
		Functions\expect( 'edd_update_order_meta' )->never();

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertArrayHasKey( 'orderData', $data_layer, 'Raw order data is independent of purchase eligibility.' );
		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );

		// The payment key authorizes viewing the receipt - it must never appear
		// in the data layer, not even inside the raw order data block.
		$this->assertStringNotContainsString( 'pk_super_secret_key', (string) wp_json_encode( $data_layer ) );
	}

	public function test_already_tracked_order_is_not_pushed_again(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_get_order_meta' )->justReturn( 1 );
		Functions\expect( 'edd_update_order_meta' )->never();

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	public function test_do_not_flag_option_drops_the_browser_guard_and_the_meta_write(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';
		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );

		// Only the purchase basis is written (#466), never the tracked flag.
		$writes = array();
		Functions\when( 'edd_update_order_meta' )->alias(
			static function ( $order_id, $key ) use ( &$writes ) {
				$writes[] = $key;
			}
		);

		$this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDNOORDERTRACKEDFLAG => true )
		)->add_datalayer_data( array() );

		$this->assertNotContains( \GTM4WP\Ecommerce\Helpers::ORDER_TRACKED_META, $writes );

		$pushed = $this->inline_script_output();
		$this->assertStringContainsString( '"event":"purchase"', $pushed );
		$this->assertStringNotContainsString( 'gtm4wp_orderid_tracked', $pushed, 'No browser guard when the admin disabled all tracked flags.' );
	}

	/**
	 * #217/#220: the ?order= + ?id= branch of resolve_payment_key() must verify
	 * the receipt hash. The genuine EDD receipt link carries
	 * order = md5( id . payment_key . email ), so a matching hash resolves the
	 * order and the purchase fires as normal.
	 */
	public function test_success_page_order_id_branch_resolves_when_the_receipt_hash_matches(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );

		$order         = $this->make_order();
		$_GET['id']    = '77';
		$_GET['order'] = md5( '77pk_super_secret_keybuyer@example.com' );

		Functions\expect( 'edd_get_order' )
			->once()
			->with( 77 )
			->andReturn( $order );
		Functions\expect( 'edd_get_order_by' )
			->once()
			->with( 'payment_key', 'pk_super_secret_key' )
			->andReturn( $order );
		Functions\expect( 'edd_update_order_meta' )
			->once()
			->with( 77, EcommerceHelpers::ORDER_TRACKED_META, 1 );

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	/**
	 * #217: a guessable order id with a WRONG (or absent) ?order= hash must
	 * resolve nothing - otherwise an unauthenticated visitor could map a
	 * sequential order id to that order's data. edd_get_order_by must never be
	 * reached and no purchase or tracked flag is written.
	 */
	public function test_success_page_order_id_branch_is_silent_when_the_receipt_hash_is_wrong(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );

		$_GET['id']    = '77';
		$_GET['order'] = 'deadbeefdeadbeefdeadbeefdeadbeef';

		Functions\when( 'edd_get_order' )->justReturn( $this->make_order() );
		// The vulnerable pre-fix branch resolved the key straight from the id via
		// edd_get_payment_key(); stub it to the real key so this test goes red if
		// the hash check is removed or that branch is ever restored.
		Functions\when( 'edd_get_payment_key' )->justReturn( 'pk_super_secret_key' );
		// The forged hash must stop resolution before the key lookup.
		Functions\expect( 'edd_get_order_by' )->never();
		Functions\expect( 'edd_update_order_meta' )->never();

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'orderData', $data_layer, 'A forged receipt hash must expose no order data at all.' );
		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	/**
	 * EDD 3.7.1 signs the receipt-link hash with a site secret and verifies it
	 * through Order::is_receipt_hash_valid() (registry row U159). The plugin
	 * cannot recompute a signed value, so an order that carries the verifier
	 * is asked and its answer decides: the signed hash EDD's link carries
	 * resolves the order and the purchase fires.
	 */
	public function test_success_page_order_id_branch_asks_an_order_that_verifies_its_own_receipt_hash(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );

		// Shaped like an HMAC-SHA256 hex digest; no md5 of the order's fields equals it.
		$signed        = str_repeat( 'a1', 32 );
		$order         = $this->make_order_verifying_receipt_hash( $signed );
		$_GET['id']    = '77';
		$_GET['order'] = $signed;

		Functions\expect( 'edd_get_order' )
			->once()
			->with( 77 )
			->andReturn( $order );
		Functions\expect( 'edd_get_order_by' )
			->once()
			->with( 'payment_key', 'pk_super_secret_key' )
			->andReturn( $order );
		Functions\expect( 'edd_update_order_meta' )
			->once()
			->with( 77, EcommerceHelpers::ORDER_TRACKED_META, 1 );

		$this->make_page_datalayer()->add_datalayer_data( array() );

		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output() );
		$this->assertSame( array( $signed ), $order->asked, 'The order itself must have been asked, once, with the hash from the URL.' );
	}

	/**
	 * The other half of the delegation: on an order that verifies its own
	 * hash, the pre-3.7.1 digest of id, key and e-mail is NOT accepted by the
	 * plugin on its own. EDD rejects it, so the plugin must too - a fallback
	 * to the digest on such an order would resolve a link EDD itself no
	 * longer honours. This test goes red if receipt_hash_matches() computes
	 * the md5 whenever the verifier says no.
	 */
	public function test_success_page_order_id_branch_does_not_fall_back_to_the_digest_on_an_order_that_verifies_its_own_hash(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );

		$digest        = md5( '77pk_super_secret_keybuyer@example.com' );
		$order         = $this->make_order_verifying_receipt_hash( str_repeat( 'a1', 32 ) );
		$_GET['id']    = '77';
		$_GET['order'] = $digest;

		Functions\when( 'edd_get_order' )->justReturn( $order );
		Functions\expect( 'edd_get_order_by' )->never();
		Functions\expect( 'edd_update_order_meta' )->never();

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'orderData', $data_layer );
		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );
		$this->assertSame( array( $digest ), $order->asked, 'EDD was asked and answered no; nothing else may have decided.' );
	}

	/**
	 * Calls receipt_hash_matches() directly: an empty hash is refused on both
	 * order shapes without consulting anything, and each shape decides its own way -
	 * the verifier on 3.7.1+, the digest on 3.0 - 3.7.0.
	 */
	public function test_receipt_hash_matches_decides_by_order_shape(): void {
		$digest    = md5( '77pk_super_secret_keybuyer@example.com' );
		$signed    = str_repeat( 'b2', 32 );
		$old_shape = $this->make_order();
		$new_shape = $this->make_order_verifying_receipt_hash( $signed );

		$this->assertFalse( PageDataLayer::receipt_hash_matches( $old_shape, '' ) );
		$this->assertFalse( PageDataLayer::receipt_hash_matches( $new_shape, '' ) );
		$this->assertSame( array(), $new_shape->asked, 'An empty hash is refused before the order is asked.' );

		$this->assertTrue( PageDataLayer::receipt_hash_matches( $old_shape, $digest ) );
		$this->assertFalse( PageDataLayer::receipt_hash_matches( $old_shape, $signed ) );

		$this->assertTrue( PageDataLayer::receipt_hash_matches( $new_shape, $signed ) );
		$this->assertFalse( PageDataLayer::receipt_hash_matches( $new_shape, $digest ) );
		$this->assertSame( array( $signed, $digest ), $new_shape->asked );
	}

	/**
	 * A present-but-wrong ?payment_key= (the key lookup finds no order) must
	 * emit nothing and write nothing - the silent-return guard on the request
	 * input, exercised with the lookup actually missing instead of a stubbed
	 * live order.
	 */
	public function test_success_page_is_silent_when_the_payment_key_matches_no_order(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		$_GET['payment_key'] = 'pk_no_such_order';

		Functions\when( 'edd_get_order_by' )->justReturn( false );
		Functions\expect( 'edd_update_order_meta' )->never();

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'orderData', $data_layer );
		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	/**
	 * A bogus ?id= (edd_get_order() finds nothing) must stop resolution before
	 * the hash comparison and before any key lookup.
	 */
	public function test_success_page_is_silent_when_the_order_id_matches_no_order(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );

		$_GET['id']    = '999999';
		$_GET['order'] = 'deadbeefdeadbeefdeadbeefdeadbeef';

		Functions\when( 'edd_get_order' )->justReturn( null );
		Functions\expect( 'edd_get_order_by' )->never();
		Functions\expect( 'edd_update_order_meta' )->never();

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'orderData', $data_layer );
		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	/**
	 * ?id= without the accompanying ?order= verification hash is not the
	 * receipt-link shape at all: the branch must not run (no order lookup from
	 * the bare id) and resolution falls through to the purchase session.
	 */
	public function test_success_page_ignores_a_bare_order_id_without_the_hash(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );

		$_GET['id'] = '77';

		Functions\expect( 'edd_get_order' )->never();
		Functions\expect( 'edd_get_order_by' )->never();
		Functions\expect( 'edd_update_order_meta' )->never();
		// Stubbed in this test's own setUp scope (TS-16): the session fallback is
		// reached and must find nothing.
		Functions\when( 'edd_get_purchase_session' )->justReturn( false );

		$data_layer = $this->make_page_datalayer(
			array( GTM4WP_OPTION_INTEGRATE_EDDORDERDATA => true )
		)->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'orderData', $data_layer );
		$this->assertStringNotContainsString( '"event":"purchase"', $this->inline_script_output() );
	}

	/**
	 * TC-14: is_singular() true with a null get_post() - the state a conflicting
	 * plugin or unusual template routing produces. The cart-page detection must
	 * decide "not a cart page" without raising a warning.
	 */
	public function test_singular_request_without_a_post_is_not_a_cart_page_and_raises_no_warning(): void {
		// Argument-sensitive: is_singular( 'download' ) stays false (this is not
		// a download page), while the bare is_singular() inside is_cart_page()
		// reports true - the exact tag-true/global-null routing under test.
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( null );

		// Promote warnings to failures: assertions alone pass straight over a
		// warning-raising read (warnings are not failures by default).
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test-only warning trap.
		set_error_handler(
			static function ( $errno, $errstr ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only.
				throw new \RuntimeException( $errstr );
			},
			E_WARNING | E_NOTICE
		);

		try {
			$data_layer = $this->make_page_datalayer()->add_datalayer_data( array() );
		} finally {
			restore_error_handler();
		}

		$this->assertStringNotContainsString( '"event":"view_cart"', $this->inline_script_output() );
		$this->assertIsArray( $data_layer );
	}

	/**
	 * #219: when EDD itself would not show the visitor the receipt (a leaked or
	 * shared success URL - edd_can_view_receipt() false), the customer identity
	 * blocks are withheld while the purchase EVENT still fires (WC parity).
	 */
	public function test_success_page_withholds_customer_identity_when_the_receipt_is_not_viewable(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		Functions\when( 'edd_can_view_receipt' )->justReturn( false );
		$_GET['payment_key'] = 'pk_super_secret_key';

		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		$data_layer = $this->make_page_datalayer(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDORDERDATA    => true,
				GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true,
			)
		)->add_datalayer_data( array() );

		// The purchase event and the order/totals still ship.
		$this->assertStringContainsString( '"event":"purchase"', $this->inline_script_output() );
		$this->assertArrayHasKey( 'orderData', $data_layer );

		// The identity blocks do not.
		$this->assertArrayNotHasKey( 'customer', $data_layer['orderData'], 'orderData.customer is withheld from a non-viewer.' );
		$this->assertArrayNotHasKey( 'new_customer', $data_layer, 'Buyer-history signals are withheld with the identity block.' );
		$this->assertArrayNotHasKey( 'customer_type', $data_layer );
		$this->assertStringNotContainsString( 'user_data', $this->inline_script_output(), 'The Enhanced Conversions block is withheld from a non-viewer.' );
		$this->assertStringNotContainsString( 'buyer@example.com', (string) wp_json_encode( $data_layer ) );
	}

	/**
	 * #219 counterpart: the buyer viewing their own receipt (edd_can_view_receipt()
	 * true) gets the full identity blocks. Pins that the withholding gate does not
	 * fire for the legitimate case.
	 */
	public function test_success_page_includes_customer_identity_for_the_buyer(): void {
		Functions\when( 'edd_is_success_page' )->justReturn( true );
		Functions\when( 'edd_can_view_receipt' )->justReturn( true );
		$_GET['payment_key'] = 'pk_super_secret_key';

		Functions\when( 'edd_get_order_by' )->justReturn( $this->make_order() );
		Functions\when( 'edd_update_order_meta' )->justReturn( true );

		$data_layer = $this->make_page_datalayer(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDORDERDATA    => true,
				GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true,
			)
		)->add_datalayer_data( array() );

		$this->assertArrayHasKey( 'customer', $data_layer['orderData'], 'The buyer sees their own customer block.' );
		$this->assertTrue( $data_layer['new_customer'] );
		$this->assertStringContainsString( 'user_data', $this->inline_script_output() );
	}

	/**
	 * Builds a minimal WP_Post-ish object for get_post() stubs.
	 *
	 * @param string $content The post content.
	 * @return \WP_Post
	 */
	private function make_post_with_content( string $content ): \WP_Post {
		$post               = new \WP_Post();
		$post->post_content = $content;

		return $post;
	}

	/**
	 * Parity with WooCommerce: EDD's own "Clear ecommerce object" option clears
	 * before its server-side events too.
	 */
	public function test_view_cart_is_cleared_only_when_enabled(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '[download_cart]' ) );
		Functions\when( 'has_shortcode' )->alias(
			static fn ( $content, $shortcode ) => str_contains( (string) $content, '[' . $shortcode . ']' )
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		$this->make_page_datalayer( array( GTM4WP_OPTION_INTEGRATE_EDDCLEARECOMMERCEDL => true ) )->add_datalayer_data( array() );
		$on = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );

		$clear = strpos( $on, '{"ecommerce":null}' );
		$this->assertNotFalse( $clear, 'The clearing push must be printed.' );
		$this->assertLessThan( strpos( $on, '"event":"view_cart"' ), $clear );
	}

	public function test_view_cart_is_not_cleared_by_default(): void {
		Functions\when( 'is_singular' )->alias( static fn ( $type = '' ) => '' === $type );
		Functions\when( 'get_post' )->justReturn( $this->make_post_with_content( '[download_cart]' ) );
		Functions\when( 'has_shortcode' )->alias(
			static fn ( $content, $shortcode ) => str_contains( (string) $content, '[' . $shortcode . ']' )
		);
		Functions\when( 'edd_get_cart_content_details' )->justReturn(
			array(
				array(
					'id'       => 55,
					'quantity' => 1,
					'price'    => 9.99,
					'tax'      => 0.0,
					'discount' => 0.0,
				),
			)
		);

		$this->make_page_datalayer()->add_datalayer_data( array() );
		$off = $this->inline_script_output( 'gtm4wp-additional-datalayer-pushes' );

		$this->assertStringContainsString( '"event":"view_cart"', $off, 'Precondition.' );
		$this->assertStringNotContainsString( '"ecommerce":null', $off );
	}
}
