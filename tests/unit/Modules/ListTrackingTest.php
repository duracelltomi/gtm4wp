<?php
/**
 * Unit tests for the WooCommerce product-list markup builder.
 *
 * @package GTM4WP
 */

namespace GTM4WP\Tests\unit\Modules;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use GTM4WP\Modules\WooCommerce\Helpers;
use GTM4WP\Modules\WooCommerce\ListTracking;
use GTM4WP\Modules\WooCommerce\ProductData;
use GTM4WP\Modules\WooCommerce\WooCommerceModule;
use GTM4WP\Options\Options;
use GTM4WP\Tests\unit\TestCase;

require_once __DIR__ . '/wc-stubs.php';

/**
 * Covers the hidden-product-data markup builders of ListTracking, with the
 * emphasis the plugin cares about most: the WooCommerce-block injection path
 * (add_productdata_to_wc_block) that uses a data-bearing string as the
 * replacement argument of preg_replace() — the PA-7 / finding #16 site whose
 * addcslashes() guard had no regression test before this file.
 */
final class ListTrackingTest extends TestCase {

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

		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $options = 0, $depth = 512 ) {
				return json_encode( $data, $options, $depth ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();

		// process_product() derives item_list_id from the list name via sanitize_title.
		Functions\when( 'sanitize_title' )->alias(
			static fn ( $title ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ), '-' ) )
		);

		// ProductData dependencies (mirrors ProductDataTest::setUp()).
		Functions\when( 'wc_get_price_including_tax' )->justReturn( 9.99 );
		Functions\when( 'wc_get_price_excluding_tax' )->justReturn( 9.99 );
		Functions\when( 'wp_get_post_terms' )->justReturn( array() );
		Functions\when( 'yoast_get_primary_term_id' )->justReturn( false );
		Functions\when( 'get_term' )->justReturn( null );
		Functions\when( 'get_term_parents_list' )->justReturn( '' );

		// Product-list context helpers.
		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'get_query_var' )->justReturn( 0 );
	}

	protected function tearDown(): void {
		// Reset the cross-request/loop globals the list callbacks read and write
		// (TS-7 isolation).
		unset(
			$GLOBALS['product'],
			$GLOBALS['woocommerce_loop'],
			$GLOBALS['gtm4wp_cart_item_proddata'],
			$GLOBALS['gtm4wp_grouped_product_ix'],
			$GLOBALS['gtm4wp_product_counter'],
			$_COOKIE[ Helpers::ONESHOT_EVENT_COOKIE ]
		);

		parent::tearDown();
	}

	/**
	 * A WC()->session double that records set() calls; used by the cart-restore
	 * one-shot tests.
	 *
	 * @return object The session object (inspect its ->sets array).
	 */
	private function stub_wc_session(): object {
		$session = new class() {
			/**
			 * Recorded set() calls, keyed by session key.
			 *
			 * @var array<string, mixed>
			 */
			public array $sets = array();

			public function get( $key ) {
				return null;
			}

			public function set( $key, $value ) {
				$this->sets[ $key ] = $value;
			}
		};

		$store          = new \stdClass();
		$store->session = $session;
		Functions\when( 'WC' )->justReturn( $store );

		return $session;
	}

	public function test_cart_item_restored_seeds_marker_and_flags_event_cookie_in_cache_safe_mode(): void {
		// Phase 3 (issue #398): restoring a removed cart item seeds the re-add marker
		// and, in cache-safe mode, sets the one-shot event cookie so the client fetches
		// the add_to_cart on the next page.
		$session = $this->stub_wc_session();

		Functions\when( 'headers_sent' )->justReturn( false );
		Functions\when( 'is_ssl' )->justReturn( false );
		$cookie_names = array();
		Functions\when( 'setcookie' )->alias(
			static function ( $name ) use ( &$cookie_names ) {
				$cookie_names[] = $name;
				return true;
			}
		);

		$this->make_list_tracking( array( GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true ) )
			->cart_item_restored( 'hash-1' );

		$this->assertSame( 'hash-1', $session->sets['gtm4wp_product_readded_to_cart'] ?? null, 'The re-add marker must be seeded in the WC session.' );
		$this->assertContains( Helpers::ONESHOT_EVENT_COOKIE, $cookie_names, 'The one-shot event cookie must be set alongside the marker in cache-safe mode.' );
	}

	/**
	 * The classic cart's Undo arrives as a background request whose HTML
	 * WooCommerce discards; the classic tracker pushes that add_to_cart, so a
	 * marker or one-shot cookie left here would repeat it on the next page.
	 */
	public function test_cart_item_restored_seeds_no_marker_for_an_excluded_line(): void {
		// #417: the restored line is in the cart already; an excluded one is not re-added.
		$session     = $this->stub_wc_session();
		$store       = WC();
		$store->cart = new class() {
			public function get_cart_item( $key ) {
				return array(
					'key'      => $key,
					'quantity' => 1,
				);
			}
		};
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_CART_ITEM )->once()->andReturn( false );

		$this->make_list_tracking()->cart_item_restored( 'hash-1' );

		$this->assertArrayNotHasKey( 'gtm4wp_product_readded_to_cart', $session->sets );
	}

	public function test_cart_item_restored_seeds_nothing_for_a_background_request(): void {
		$session = $this->stub_wc_session();

		Functions\when( 'headers_sent' )->justReturn( false );
		Functions\when( 'is_ssl' )->justReturn( false );
		$cookie_names = array();
		Functions\when( 'setcookie' )->alias(
			static function ( $name ) use ( &$cookie_names ) {
				$cookie_names[] = $name;
				return true;
			}
		);

		$server_backup                    = $_SERVER;
		$get_backup                       = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test fixture backup.
		$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
		$_GET['undo_item']                = 'hash-1'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test fixture.
		try {
			$this->make_list_tracking( array( GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true ) )
				->cart_item_restored( 'hash-1' );
		} finally {
			$_SERVER = $server_backup;
			$_GET    = $get_backup;
		}

		$this->assertSame( array(), $session->sets, 'No re-add marker for a background Undo.' );
		$this->assertSame( array(), $cookie_names, 'No one-shot cookie for a background Undo.' );
	}

	/**
	 * Any other background restore - a side cart's own undo action posting
	 * the cart item key, with no undo_item - is never seen by the classic
	 * tracker, so the marker must still be written (R48 #387).
	 */
	public function test_cart_item_restored_keeps_the_marker_for_a_background_restore_that_is_not_the_classic_undo(): void {
		$session = $this->stub_wc_session();

		$server_backup                    = $_SERVER;
		$get_backup                       = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test fixture backup.
		$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
		unset( $_GET['undo_item'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test fixture.
		try {
			$this->make_list_tracking()->cart_item_restored( 'hash-1' );
		} finally {
			$_SERVER = $server_backup;
			$_GET    = $get_backup;
		}

		$this->assertSame( array( 'gtm4wp_product_readded_to_cart' => 'hash-1' ), $session->sets );
	}

	/**
	 * A no-JS Undo is a full page load. In an Android in-app browser it carries
	 * the app's package name as X-Requested-With, which is not a background
	 * request, so the marker must still be written (#477).
	 */
	public function test_cart_item_restored_keeps_the_marker_for_an_undo_page_load_in_an_android_in_app_browser(): void {
		$session = $this->stub_wc_session();

		$server_backup                    = $_SERVER;
		$get_backup                       = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test fixture backup.
		$_SERVER['HTTP_X_REQUESTED_WITH'] = 'com.instagram.android';
		$_GET['undo_item']                = 'hash-1'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test fixture.
		try {
			$this->make_list_tracking()->cart_item_restored( 'hash-1' );
		} finally {
			$_SERVER = $server_backup;
			$_GET    = $get_backup;
		}

		$this->assertSame( array( 'gtm4wp_product_readded_to_cart' => 'hash-1' ), $session->sets );
	}

	public function test_cart_item_restored_does_not_flag_event_cookie_when_cache_safe_off(): void {
		$session = $this->stub_wc_session();

		Functions\when( 'headers_sent' )->justReturn( false );
		$cookie_names = array();
		Functions\when( 'setcookie' )->alias(
			static function ( $name ) use ( &$cookie_names ) {
				$cookie_names[] = $name;
				return true;
			}
		);

		$this->make_list_tracking()->cart_item_restored( 'hash-1' );

		$this->assertSame( 'hash-1', $session->sets['gtm4wp_product_readded_to_cart'] ?? null );
		$this->assertSame( array(), $cookie_names, 'No event cookie may be set unless the cache-safe mode is on.' );
	}

	/**
	 * Builds a ListTracking instance backed by real Options + ProductData.
	 *
	 * @param array<string, mixed> $stored Stored option values.
	 * @return ListTracking
	 */
	private function make_list_tracking( array $stored = array() ): ListTracking {
		Functions\when( 'get_option' )->justReturn( $stored );

		$options = new Options( ( new WooCommerceModule() )->defaults() );

		return new ListTracking( $options, new ProductData( $options ) );
	}

	/**
	 * Builds a stubbed simple product.
	 *
	 * @param array<string, mixed> $data Product data overrides.
	 * @return \WC_Product
	 */
	private function make_product( array $data = array() ): \WC_Product {
		return new \WC_Product(
			array_merge(
				array(
					'id'    => 123,
					'title' => 'Test Product',
					'sku'   => 'SKU-1',
				),
				$data
			)
		);
	}

	public function test_extra_tag_returns_false_for_non_product(): void {
		$list_tracking = $this->make_list_tracking();

		// null product -> void (returns null); a non-WC_Product -> false.
		$this->assertNull( $list_tracking->get_product_list_item_extra_tag( null, '', 1, 'https://x' ) );
		$this->assertFalse( $list_tracking->get_product_list_item_extra_tag( 'not a product', '', 1, 'https://x' ) );
	}

	public function test_extra_tag_builds_hidden_span_with_escaped_json(): void {
		$list_tracking = $this->make_list_tracking();

		$tag = $list_tracking->get_product_list_item_extra_tag(
			$this->make_product(),
			'',
			1,
			'https://example.com/product/'
		);

		$this->assertIsString( $tag );
		$this->assertStringContainsString( 'class="gtm4wp_productdata"', $tag );
		$this->assertStringContainsString( 'data-gtm4wp_product_data="', $tag );
		// The JSON is written into an HTML attribute, so its quotes must be
		// esc_attr()-encoded (&quot;), never left as raw " that would break out.
		$this->assertStringContainsString( '&quot;item_name&quot;', $tag );
		$this->assertStringNotContainsString( '"item_name"', $tag );
	}

	/**
	 * On a search results page the list name reported for the impression is
	 * "Search Results" (the is_search() branch of get_product_list_item_extra_tag).
	 */
	public function test_extra_tag_uses_search_results_list_name_on_search(): void {
		Functions\when( 'is_search' )->justReturn( true );

		$tag = $this->make_list_tracking()->get_product_list_item_extra_tag(
			$this->make_product(),
			'',
			1,
			'https://example.com/product/'
		);

		$this->assertStringContainsString( 'Search Results', (string) $tag );
	}

	/**
	 * Regression for PA-7 / finding #16. add_productdata_to_wc_block() injects a
	 * data-bearing span as the *replacement* argument of preg_replace(); a
	 * product field containing a `$n` sequence must survive verbatim rather than
	 * being interpreted as a backreference and rewritten to a captured group.
	 *
	 * The source guards this with addcslashes( $tag, '\\$' ). Removing that guard
	 * makes `$1` below resolve to the class-attribute capture group instead of the
	 * literal text — this test fails if the guard is reverted.
	 */
	public function test_add_productdata_to_wc_block_preserves_dollar_backreference_sequences(): void {
		$list_tracking = $this->make_list_tracking();

		// Product name carries a literal `$1` — the exact sequence preg_replace
		// would otherwise treat as a replacement backreference. The source's
		// addcslashes also escapes `\`, so `\1` is covered by the same guard; `$1`
		// is asserted here because JSON does not double it the way it doubles `\`.
		$product = $this->make_product( array( 'title' => 'Deal $1 special' ) );
		$data    = (object) array( 'permalink' => 'https://example.com/product/' );
		$content = '<li class="wc-block-grid__product first">ORIGINAL PRODUCT ITEM</li>';

		$result = $list_tracking->add_productdata_to_wc_block( $content, $data, $product );

		// The original <li> element is preserved (leading $0 in the replacement).
		$this->assertStringContainsString( 'ORIGINAL PRODUCT ITEM', $result );
		// The injected data-bearing span is present.
		$this->assertStringContainsString( 'data-gtm4wp_product_data="', $result );
		// The literal `$1` survives verbatim inside the product name. Without the
		// addcslashes() guard, preg_replace would rewrite `$1` to capture group 1
		// (the class-attribute opening quote), producing `Deal " special`.
		$this->assertStringContainsString( 'Deal $1 special', $result );
	}

	/**
	 * The Product Collection block renders each product as a
	 * <li class="wc-block-product post-{ID} ..."> without firing the classic
	 * list hooks, so add_productdata_to_product_collection_block() must inject one
	 * hidden data span per product item.
	 */
	public function test_product_collection_injects_span_for_each_product(): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->alias(
			fn ( $id ) => $this->make_product( array( 'id' => (int) $id ) )
		);

		$block   = array(
			'blockName' => 'woocommerce/product-collection',
			'attrs'     => array(),
		);
		$content = '<ul class="wc-block-product-template">'
			. '<li class="wc-block-product post-123 type-product"><a href="/p1/">A</a></li>'
			. '<li class="wc-block-product post-456 type-product"><a href="/p2/">B</a></li>'
			. '</ul>';

		$result = $list_tracking->add_productdata_to_product_collection_block( $content, $block );

		$this->assertSame( 2, substr_count( $result, 'class="gtm4wp_productdata"' ), 'One data span per product item.' );
		// Default collection reports the generic list name.
		$this->assertStringContainsString( 'Product Collection', $result );
		// Original markup is preserved (the span is appended after the <li> tag).
		$this->assertStringContainsString( 'post-123', $result );
		$this->assertStringContainsString( 'post-456', $result );
	}

	/**
	 * The filter runs on every render_block, so it must be a no-op for any block
	 * other than woocommerce/product-collection.
	 */
	public function test_product_collection_ignores_other_blocks(): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );

		$content = '<li class="wc-block-product post-123">X</li>';
		$result  = $list_tracking->add_productdata_to_product_collection_block(
			$content,
			array(
				'blockName' => 'core/paragraph',
				'attrs'     => array(),
			)
		);

		$this->assertSame( $content, $result );
		$this->assertStringNotContainsString( 'gtm4wp_productdata', $result );
	}

	/**
	 * A non-product <li> inside the collection (pagination, layout wrappers) has
	 * neither the wc-block-product class nor a post-{ID}, so it must be left alone.
	 */
	public function test_product_collection_skips_non_product_list_items(): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->alias(
			fn ( $id ) => $this->make_product( array( 'id' => (int) $id ) )
		);

		$content = '<ul class="wc-block-product-template">'
			. '<li class="wc-block-pagination-numbers">1</li>'
			. '<li class="wc-block-product post-123">P</li>'
			. '</ul>';

		$result = $list_tracking->add_productdata_to_product_collection_block(
			$content,
			array(
				'blockName' => 'woocommerce/product-collection',
				'attrs'     => array(),
			)
		);

		$this->assertSame( 1, substr_count( $result, 'class="gtm4wp_productdata"' ) );
	}

	/**
	 * The block's "collection" preset attribute maps to a friendlier GA4
	 * item_list_name (mirroring the shortcode/widget list names).
	 */
	public function test_product_collection_maps_preset_to_list_name(): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->alias(
			fn ( $id ) => $this->make_product( array( 'id' => (int) $id ) )
		);

		$result = $list_tracking->add_productdata_to_product_collection_block(
			'<li class="wc-block-product post-123">P</li>',
			array(
				'blockName' => 'woocommerce/product-collection',
				'attrs'     => array( 'collection' => 'woocommerce/product-collection/on-sale' ),
			)
		);

		$this->assertStringContainsString( 'Sale Products', $result );
	}

	/**
	 * The whole collection mapping, pinned as a literal table.
	 *
	 * The slugs are WooCommerce's, so this is what breaks when they rename one or
	 * when someone edits a name without its id (upstream registry U26). Only the
	 * default collection was asserted before. Four of the presets deliberately
	 * share an identity with the legacy grid block they replace, so a store that
	 * migrates a block keeps its GA4 list - which is only true while both sides
	 * agree, and this is the side that can be tested here.
	 *
	 * @param string $collection The block's collection attribute.
	 * @param string $name       The list name it must report.
	 * @param string $id         The stable id it must report.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_product_collection_identities' )]
	public function test_product_collection_preset_reports_its_own_identity( string $collection, string $name, string $id ): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->alias(
			fn ( $product_id ) => $this->make_product( array( 'id' => (int) $product_id ) )
		);

		$result = $list_tracking->add_productdata_to_product_collection_block(
			'<li class="wc-block-product post-123">P</li>',
			array(
				'blockName' => 'woocommerce/product-collection',
				'attrs'     => '' === $collection ? array() : array( 'collection' => $collection ),
			)
		);

		$item = $this->decode_product_data( $result );

		$this->assertSame( $name, $item['item_list_name'] );
		$this->assertSame( $id, $item['item_list_id'] );
	}

	/**
	 * WooCommerce's 14 core Product Collection slugs (CoreCollectionNames,
	 * measured 2026-08-06 against WC trunk and the 11.0.0 tag), plus the
	 * no-collection case that stands for a custom query or a third-party
	 * collection.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function provide_product_collection_identities(): array {
		return array(
			'product catalog' => array( 'woocommerce/product-collection/product-catalog', 'General Product List', 'general-product-list' ),
			'on sale'         => array( 'woocommerce/product-collection/on-sale', 'Sale Products', 'sale-products' ),
			'best sellers'    => array( 'woocommerce/product-collection/best-sellers', 'Best Selling Products', 'best-selling-products' ),
			'top rated'       => array( 'woocommerce/product-collection/top-rated', 'Top Rated Products', 'top-rated-products' ),
			'new arrivals'    => array( 'woocommerce/product-collection/new-arrivals', 'New Products', 'new-products' ),
			'featured'        => array( 'woocommerce/product-collection/featured', 'Featured Products', 'featured-products' ),
			'related'         => array( 'woocommerce/product-collection/related', 'Related Products', 'related-products' ),
			'upsells'         => array( 'woocommerce/product-collection/upsells', 'Upsell Products', 'upsell-products' ),
			'cross-sells'     => array( 'woocommerce/product-collection/cross-sells', 'Cross-Sell Products', 'cross-sell-products' ),
			'hand-picked'     => array( 'woocommerce/product-collection/hand-picked', 'Handpicked Products', 'handpicked-products' ),
			'by category'     => array( 'woocommerce/product-collection/by-category', 'Product Category List', 'product-category-list' ),
			'by tag'          => array( 'woocommerce/product-collection/by-tag', 'Products By Tag', 'products-by-tag' ),
			'by brand'        => array( 'woocommerce/product-collection/by-brand', 'Products By Brand', 'products-by-brand' ),
			'cart contents'   => array( 'woocommerce/product-collection/cart-contents', 'Cart Contents', 'cart-contents' ),
			'custom query'    => array( '', 'Product Collection', 'product-collection' ),
		);
	}

	/**
	 * WooCommerce gives the legacy grid-block filter no block context, so this
	 * path can only write a generic placeholder pair that the frontend tracker
	 * replaces from the wp-block-{name} class on the grid container. What PHP owes
	 * that arrangement is a pair that is *consistent* - the name and the id of the
	 * same list - because an unknown block class leaves exactly this pair in place.
	 * A name that does not match its id would collapse every grid on the page onto
	 * one id in GA4, which is the defect this change fixes on the JS side.
	 *
	 * @return void
	 */
	public function test_wc_block_span_carries_a_matching_name_and_id_pair(): void {
		$this->stub_translated_locale();

		$result = $this->make_list_tracking()->add_productdata_to_wc_block(
			'<li class="wc-block-grid__product first">ITEM</li>',
			(object) array( 'permalink' => 'https://example.com/product/' ),
			$this->make_product()
		);

		$item = $this->decode_product_data( $result );

		$this->assertSame( 'DE General Product List', $item['item_list_name'] );
		$this->assertSame( 'general-product-list', $item['item_list_id'] );
	}

	/**
	 * PA-7 / TC-6: the injection uses preg_replace_callback (not a data-bearing
	 * replacement string), so a product field carrying a literal `$1` survives
	 * verbatim rather than being interpreted as a backreference.
	 */
	public function test_product_collection_preserves_dollar_sequences_in_product_name(): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->alias(
			fn ( $id ) => $this->make_product(
				array(
					'id'    => (int) $id,
					'title' => 'Deal $1 special',
				)
			)
		);

		$result = $list_tracking->add_productdata_to_product_collection_block(
			'<li class="wc-block-product post-123">ITEM</li>',
			array(
				'blockName' => 'woocommerce/product-collection',
				'attrs'     => array(),
			)
		);

		$this->assertStringContainsString( 'Deal $1 special', $result );
		$this->assertStringContainsString( 'ITEM', $result );
	}

	public function test_add_to_cart_link_filter_adds_data_for_a_standalone_button(): void {
		// The [add_to_cart] shortcode renders a button outside a product loop, so it
		// gets no .gtm4wp_productdata list markup; the data is attached to the button
		// itself so the frontend click handler can still fire add_to_cart (#110).
		Functions\when( 'doing_action' )->justReturn( false );

		$result = $this->make_list_tracking()->add_to_cart_link_filter(
			'<a href="?add-to-cart=123" class="button add_to_cart_button ajax_add_to_cart">Add to cart</a>',
			$this->make_product()
		);

		$this->assertStringContainsString( 'data-gtm4wp_product_data=', $result, 'A standalone add-to-cart button must carry its product data.' );
		$this->assertStringContainsString( 'Test Product', $result, 'The encoded data must include the actual product.' );
	}

	/**
	 * Values another callback on the same WooCommerce filter can hand over.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function non_string_link_cases(): array {
		return array(
			'null'  => array( null ),
			'false' => array( false ),
			'array' => array( array( 'x' ) ),
		);
	}

	/**
	 * A theme's earlier callback returned null on a live store (Woodmart, 2026-12-02)
	 * and the string-typed helper threw a TypeError on every product list.
	 *
	 * @param mixed $link The value the filter received.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'non_string_link_cases' )]
	public function test_link_filters_pass_a_non_string_through_untouched( $link ): void {
		Functions\when( 'doing_action' )->justReturn( false );
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );

		$this->assertSame( $link, $list_tracking->add_to_cart_link_filter( $link, $this->make_product() ) );

		$GLOBALS['gtm4wp_cart_item_proddata'] = array(
			'item_id'   => 1,
			'item_name' => 'X',
		);
		$this->assertSame( $link, $list_tracking->cart_item_remove_link_filter( $link ) );
	}

	public function test_add_to_cart_link_filter_skips_buttons_inside_a_product_loop(): void {
		// Inside a loop the .gtm4wp_productdata span already carries the data, so the
		// button must be left untouched to avoid duplicating it.
		Functions\when( 'doing_action' )->justReturn( true );

		$link   = '<a href="?add-to-cart=123" class="button add_to_cart_button">Add to cart</a>';
		$result = $this->make_list_tracking()->add_to_cart_link_filter( $link, $this->make_product() );

		$this->assertSame( $link, $result, 'A loop add-to-cart button must not be modified.' );
	}

	public function test_add_to_cart_link_filter_skips_non_simple_products(): void {
		// Variable/grouped buttons are "Select options" links to the product page,
		// so there is no inline add to track at this point.
		Functions\when( 'doing_action' )->justReturn( false );

		$link   = '<a href="?add-to-cart=123" class="button add_to_cart_button">Select options</a>';
		$result = $this->make_list_tracking()->add_to_cart_link_filter(
			$link,
			$this->make_product( array( 'type' => 'variable' ) )
		);

		$this->assertSame( $link, $result );
	}

	/**
	 * Sets up the WP functions quick_view_before_single_product() reads.
	 *
	 * @param \WC_Product $product The product wc_get_product() returns.
	 * @return void
	 */
	private function stub_quick_view_env( \WC_Product $product ): void {
		Functions\when( 'get_the_ID' )->justReturn( 123 );
		Functions\when( 'wc_get_product' )->justReturn( $product );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
	}

	public function test_quick_view_outputs_event_only_when_tracking_disabled(): void {
		// Gate off: only the bare view_item event, no product/ecommerce data.
		$this->stub_quick_view_env( $this->make_product() );

		ob_start();
		$this->make_list_tracking()->quick_view_before_single_product();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'id="gtm4wp_quickview_data"', $out );
		$this->assertStringNotContainsString( 'ecommerce', $out );
		$this->assertStringNotContainsString( 'productType', $out );
	}

	public function test_quick_view_simple_product_adds_ecommerce_block(): void {
		$this->stub_quick_view_env( $this->make_product() );

		ob_start();
		$this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
			->quick_view_before_single_product();
		$out = ob_get_clean();

		// The default (simple) branch carries the ecommerce item and is not variable.
		$this->assertStringContainsString( 'ecommerce', $out );
		$this->assertStringContainsString( 'productIsVariable', $out );
		$this->assertStringContainsString( 'view_item', $out );
	}

	/**
	 * #594: the quick view `value` is a number even when a filter drops the
	 * price or makes it text.
	 */
	public function test_quick_view_value_is_a_number_whatever_the_filter_does_to_the_price(): void {
		$price = null;
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )->andReturnUsing(
			static function ( $item ) use ( &$price ) {
				unset( $item['price'] );
				return null === $price ? $item : array( 'price' => $price ) + $item;
			}
		);
		$this->stub_quick_view_env( $this->make_product() );

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $errno, string $errstr ): bool {
				throw new \ErrorException( $errstr, 0, $errno ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);

		try {
			foreach ( array( array( null, 0 ), array( '12,50', 0 ), array( '12.5', 12.5 ) ) as list( $price, $expected ) ) {
				ob_start();
				$this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
					->quick_view_before_single_product();
				$out = (string) ob_get_clean();

				$this->assertSame( 1, preg_match( '/data-gtm4wp_datalayer="([^"]*)"/', $out, $m ) );
				$pushed = json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
				$this->assertSame( $expected, $pushed['ecommerce']['value'], var_export( $price, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			}
		} finally {
			restore_error_handler();
		}
	}

	public function test_quick_view_variable_product_sets_flag_without_ecommerce(): void {
		$this->stub_quick_view_env( $this->make_product( array( 'type' => 'variable' ) ) );

		ob_start();
		$this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
			->quick_view_before_single_product();
		$out = ob_get_clean();

		// The variable branch reports productIsVariable but builds no ecommerce block.
		$this->assertStringContainsString( 'productIsVariable', $out );
		$this->assertStringNotContainsString( 'ecommerce', $out );
	}

	public function test_cart_item_product_filter_stores_proddata_global_and_returns_product(): void {
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/p/' );

		$product = $this->make_product();
		$result  = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
			->cart_item_product_filter(
				$product,
				array(
					'line_subtotal' => 10.0,
					'line_total'    => 10.0,
					'quantity'      => 1,
				)
			);

		$this->assertSame( $product, $result, 'The filter must return the product unchanged.' );
		$this->assertIsArray( $GLOBALS['gtm4wp_cart_item_proddata'] );
		$this->assertSame( 'Test Product', $GLOBALS['gtm4wp_cart_item_proddata']['item_name'] );
	}

	/**
	 * A cart line is priced on the purchase basis (#519): with "exclude tax" on,
	 * net even when the shop displays prices with tax.
	 */
	public function test_cart_item_price_is_net_with_exclude_tax_even_when_the_shop_displays_gross(): void {
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/p/' );
		Functions\when( 'get_option' )->alias(
			static fn ( $key ) => 'woocommerce_tax_display_shop' === $key ? 'incl' : array(
				GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
				GTM4WP_OPTION_INTEGRATE_WCEXCLUDETAX     => true,
			)
		);
		$options = new Options( ( new WooCommerceModule() )->defaults() );

		( new ListTracking( $options, new ProductData( $options ) ) )->cart_item_product_filter(
			$this->make_product(),
			array(
				'line_subtotal'     => 20.0,
				'line_subtotal_tax' => 4.0,
				'line_total'        => 20.0,
				'quantity'          => 2,
			)
		);

		$this->assertSame( 10.0, $GLOBALS['gtm4wp_cart_item_proddata']['price'] );
	}

	/**
	 * #531: a variation carries its purchase-basis price only where it differs
	 * from WooCommerce's display_price, i.e. "Exclude tax" with a gross shop
	 * display; every other combination leaves the variation data untouched.
	 */
	public function test_a_variation_carries_the_purchase_basis_price_only_where_it_differs(): void {
		Functions\when( 'wc_get_price_including_tax' )->justReturn( 12.1 );
		Functions\when( 'wc_get_price_excluding_tax' )->justReturn( 10.0 );
		$variation = $this->make_product();
		$data      = array( 'display_price' => 12.1 );

		$cases = array(
			'exclude tax, shop gross' => array( true, 'incl', 10.0 ),
			'exclude tax, shop net'   => array( true, 'excl', null ),
			'gross, shop gross'       => array( false, 'incl', null ),
			'gross, shop net'         => array( false, 'excl', null ),
		);

		foreach ( $cases as $label => list( $exclude_tax, $display, $expected ) ) {
			Functions\when( 'get_option' )->alias(
				static fn ( $key ) => 'woocommerce_tax_display_shop' === $key ? $display : array(
					GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true,
					GTM4WP_OPTION_INTEGRATE_WCEXCLUDETAX => $exclude_tax,
				)
			);
			$options = new Options( ( new WooCommerceModule() )->defaults() );

			$result = ( new ListTracking( $options, new ProductData( $options ) ) )->add_basis_price_to_variation( $data, null, $variation );

			$this->assertSame( $expected, $result[ ListTracking::VARIATION_BASIS_PRICE_KEY ] ?? null, $label );
			$this->assertSame( 12.1, $result['display_price'], $label . ': display_price is never changed.' );
		}

		$this->assertSame( 'not data', $this->make_list_tracking()->add_basis_price_to_variation( 'not data' ) );
	}

	/**
	 * RI-14: PHP writes the basis price under this key and the tracker reads it
	 * under a literal; only reading the JS source catches a rename on one side.
	 *
	 * @return void
	 */
	public function test_variation_basis_price_key_matches_the_javascript_reader(): void {
		// A local source file in this repository, not a remote URL.
		$js = file_get_contents( dirname( __DIR__, 3 ) . '/js/frontend/gtm4wp-woocommerce.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->assertIsString( $js, 'The tracker source must be readable to verify the key contract.' );
		$this->assertStringContainsString(
			'product_variation.' . ListTracking::VARIATION_BASIS_PRICE_KEY,
			(string) $js,
			'gtm4wp-woocommerce.js must read the variation key PHP writes (#531).'
		);
	}

	/**
	 * An excluded line clears the per-row global, so its remove link cannot carry
	 * the previous row's data (#417).
	 */
	public function test_an_excluded_cart_line_clears_the_remove_link_data(): void {
		$list_tracking                        = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		$GLOBALS['gtm4wp_cart_item_proddata'] = array( 'item_name' => 'Previous row' );
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_CART_ITEM )->once()->andReturn( false );

		$product = $this->make_product();
		$this->assertSame(
			$product,
			$list_tracking->cart_item_product_filter(
				$product,
				array(
					'line_subtotal' => 10.0,
					'quantity'      => 1,
				)
			)
		);

		$this->assertSame( '', $GLOBALS['gtm4wp_cart_item_proddata'] );
		$this->assertSame( '<a href="?remove_item=k">x</a>', $list_tracking->cart_item_remove_link_filter( '<a href="?remove_item=k">x</a>' ) );
	}

	public function test_cart_item_product_filter_passes_null_source_when_called_without_a_cart_item(): void {
		// #39: the "null when there is no per-line source" contract. Called with only the
		// product (its $cart_item default), the source handed to process_product - and so
		// to the gtm4wp_eec_item_with_source filter's third argument - must be NULL, not
		// the empty-array default.
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/p/' );

		$captured_source = 'unset';
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )
			->once()
			->andReturnUsing(
				static function ( $item, $context, $source ) use ( &$captured_source ) {
					$captured_source = $source;
					return $item;
				}
			);

		$this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
			->cart_item_product_filter( $this->make_product() );

		$this->assertNull( $captured_source, 'With no cart item, the downstream source is null (no per-line source), not an empty array.' );
	}

	public function test_cart_item_remove_link_filter_injects_data_and_resets_global(): void {
		// The constructor resets the per-item global, so stage it AFTER building.
		$list_tracking                        = $this->make_list_tracking();
		$GLOBALS['gtm4wp_cart_item_proddata'] = array( 'item_name' => 'Test Product' );

		$out = $list_tracking->cart_item_remove_link_filter( '<a href="?remove_item=abc">x</a>' );

		$this->assertStringContainsString( 'data-gtm4wp_product_data="', $out, 'The remove link must carry the product data.' );
		// The JSON is written into an HTML attribute (esc_attr), so its quotes are
		// encoded, never raw " that would break out of the attribute (TS-2).
		$this->assertStringContainsString( '&quot;item_name&quot;', $out );
		$this->assertStringNotContainsString( '"item_name"', $out );
		$this->assertSame( '', $GLOBALS['gtm4wp_cart_item_proddata'], 'The per-item global must be reset after use.' );
	}

	/**
	 * The sibling of test_add_productdata_to_wc_block_preserves_dollar_backreference_sequences:
	 * this injector reaches preg_replace through Helpers::str_replace_first(), so the
	 * addcslashes() guard on the block injector never covered it. Here the match is
	 * `href="` - it contains a quote - so expanding a $0 from product data lands a raw
	 * quote inside the esc_attr'd attribute and terminates it (PA-7 / RI-17).
	 */
	public function test_cart_item_remove_link_filter_keeps_backreference_sequences_out_of_the_attribute(): void {
		$list_tracking                        = $this->make_list_tracking();
		$GLOBALS['gtm4wp_cart_item_proddata'] = array( 'item_name' => 'Deal $0 special' );

		$out = $list_tracking->cart_item_remove_link_filter( '<a href="?remove_item=abc">x</a>' );

		// The literal `$0` survives verbatim in the product name...
		$this->assertStringContainsString( 'Deal $0 special', $out );
		// ...and the matched text was not substituted in its place.
		$this->assertStringNotContainsString( 'Deal href=" special', $out );
		// Both directions: exactly one href attribute, so nothing broke out of the
		// data attribute to create a second one.
		$this->assertSame( 1, substr_count( $out, 'href="' ), 'No injected duplicate href attribute.' );
	}

	public function test_cart_item_remove_link_filter_returns_link_unchanged_without_global(): void {
		// No product data staged (non-array/unset global) -> the link is untouched.
		unset( $GLOBALS['gtm4wp_cart_item_proddata'] );
		$link = '<a href="?remove_item=abc">x</a>';

		$this->assertSame( $link, $this->make_list_tracking()->cart_item_remove_link_filter( $link ) );
	}

	/**
	 * #593 (the rest of #529): every item site of this class leaves out an item
	 * the item filter did not return as a non-empty array. Warnings and
	 * deprecations are promoted, so a junk span or a PHP notice fails too.
	 */
	public function test_an_item_filter_returning_no_item_leaves_the_item_out_at_every_site(): void {
		$return = null;
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )->andReturnUsing(
			static function () use ( &$return ) {
				return $return;
			}
		);
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/p' );
		$this->stub_quick_view_env( $this->make_product() );

		$link = '<a href="?add-to-cart=123">Add to cart</a>';

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $errno, string $errstr ): bool {
				throw new \ErrorException( $errstr, 0, $errno ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);

		try {
			foreach ( array( true, 1, 'x', null, false, array() ) as $return ) {
				$label         = var_export( $return, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );

				$GLOBALS['product'] = $this->make_product();
				ob_start();
				$list_tracking->single_add_to_cart_tracking();
				$this->assertSame( '', ob_get_clean(), $label . ': single product span' );

				$this->assertSame( $link, $list_tracking->add_to_cart_link_filter( $link, $this->make_product() ), $label . ': shortcode button' );

				$list_tracking->cart_item_product_filter( $this->make_product(), array( 'quantity' => 1 ) );
				$this->assertSame( $link, $list_tracking->cart_item_remove_link_filter( $link ), $label . ': cart remove link' );

				$this->assertFalse( $list_tracking->get_product_list_item_extra_tag( $this->make_product(), 'Shop', 1, 'https://x' ), $label . ': list span' );

				ob_start();
				$list_tracking->quick_view_before_single_product();
				$this->assertStringNotContainsString( 'ecommerce', ob_get_clean(), $label . ': quick view' );

				$GLOBALS['gtm4wp_grouped_product_ix'] = 1;
				$this->assertSame( 'Label', $list_tracking->grouped_product_list_column_label( 'Label', $this->make_product() ), $label . ': grouped list' );
				$this->assertSame( 2, $GLOBALS['gtm4wp_grouped_product_ix'], $label . ': a skipped row still takes its position.' );
			}
		} finally {
			restore_error_handler();
		}
	}

	public function test_single_add_to_cart_tracking_outputs_hidden_span_when_enabled(): void {
		$GLOBALS['product'] = $this->make_product();

		ob_start();
		$this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
			->single_add_to_cart_tracking();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'class="gtm4wp_single_productdata"', $out );
		$this->assertStringContainsString( 'data-gtm4wp_product_data="', $out );
		$this->assertStringContainsString( '&quot;item_name&quot;', $out );
	}

	/**
	 * #462: WooCommerce's blockified Add to Cart + Options block scans the output
	 * of the add-to-cart hooks and falls back to a legacy full-page POST form when
	 * it finds any INPUT, TEXTAREA, SELECT, BUTTON or FORM tag, which disables the
	 * interactive add to cart. The markup this method prints must therefore never
	 * contain a form element. Both directions of the fix: the span is asserted
	 * present above, the form elements are asserted absent here.
	 */
	public function test_single_add_to_cart_tracking_output_contains_no_form_elements(): void {
		$GLOBALS['product'] = $this->make_product();

		ob_start();
		$this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
			->single_add_to_cart_tracking();
		$out = ob_get_clean();

		$this->assertNotSame( '', $out, 'The tracking markup must still be printed.' );
		$this->assertDoesNotMatchRegularExpression(
			'/<\s*(input|textarea|select|button|form)\b/i',
			$out,
			'The add-to-cart hook output must not contain a form element, or WooCommerce renders the block in legacy mode.'
		);
	}

	/**
	 * The span class deliberately differs from the .gtm4wp_productdata list markup:
	 * that class is swept page-wide into view_item_list impressions by the frontend
	 * tracker, and a product detail page must not join them.
	 */
	public function test_single_add_to_cart_tracking_span_does_not_reuse_the_list_markup_class(): void {
		$GLOBALS['product'] = $this->make_product();

		ob_start();
		$this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) )
			->single_add_to_cart_tracking();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'class="gtm4wp_productdata"', $out );
	}

	public function test_single_add_to_cart_tracking_outputs_nothing_when_disabled(): void {
		$GLOBALS['product'] = $this->make_product();

		ob_start();
		$this->make_list_tracking()->single_add_to_cart_tracking();
		$out = ob_get_clean();

		$this->assertSame( '', $out, 'The tracking markup must not be printed when e-commerce tracking is off.' );
	}

	public function test_grouped_product_list_column_label_appends_hidden_span(): void {
		// The constructor seeds the grouped index (to 1); reset it AFTER building.
		$list_tracking                        = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		$GLOBALS['gtm4wp_grouped_product_ix'] = 0;

		$out = $list_tracking->grouped_product_list_column_label( 'Qty', $this->make_product() );

		$this->assertStringContainsString( 'Qty', $out, 'The original label must be preserved.' );
		$this->assertStringContainsString( 'class="gtm4wp_productdata"', $out );
		$this->assertStringContainsString( '&quot;item_name&quot;', $out );
		$this->assertSame( 1, $GLOBALS['gtm4wp_grouped_product_ix'], 'The grouped index must advance.' );
	}

	public function test_grouped_product_list_column_label_returns_label_without_product(): void {
		$this->assertSame(
			'Qty',
			$this->make_list_tracking()->grouped_product_list_column_label( 'Qty', null ),
			'A missing product must leave the label untouched.'
		);
	}

	public function test_grouped_block_item_appends_the_child_span_starting_at_index_one(): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		$child         = $this->make_product( array( 'id' => 31 ) );
		Functions\when( 'wc_get_product' )->alias(
			static function ( $id ) use ( $child ) {
				return 31 === $id ? $child : false;
			}
		);

		$out = $list_tracking->grouped_product_block_item_data( '<div>qty</div>', array(), new \WP_Block( array(), array( 'postId' => 31 ) ) );

		$this->assertStringStartsWith( '<div>qty</div>', $out, 'The selector markup must be kept.' );
		$this->assertStringContainsString( 'class="gtm4wp_productdata"', $out );
		$this->assertStringContainsString( '&quot;internal_id&quot;:31', $out );
		$this->assertStringContainsString( '&quot;index&quot;:1', $out, 'The first child keeps list position 1.' );
		$this->assertSame( 2, $GLOBALS['gtm4wp_grouped_product_ix'] );
	}

	public function test_grouped_block_item_skips_the_parent_pass(): void {
		// Core renders the inner blocks once with the grouped parent's context
		// before the item block renders the children (D58, verifier trace).
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->justReturn(
			$this->make_product(
				array(
					'id'   => 60,
					'type' => 'grouped',
				)
			)
		);

		$out = $list_tracking->grouped_product_block_item_data( '<a>View</a>', array(), new \WP_Block( array(), array( 'postId' => 60 ) ) );

		$this->assertSame( '<a>View</a>', $out );
		$this->assertSame( 1, $GLOBALS['gtm4wp_grouped_product_ix'], 'The parent pass must not spend a list position.' );
	}

	/**
	 * Inputs that must leave the selector markup untouched.
	 *
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public static function grouped_block_passthrough_cases(): array {
		return array(
			'empty content'      => array( '', array( 'postId' => 31 ) ),
			'no block instance'  => array( '<div>qty</div>', null ),
			'no postId context'  => array( '<div>qty</div>', array() ),
			'unknown product id' => array( '<div>qty</div>', array( 'postId' => 999 ) ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'grouped_block_passthrough_cases' )]
	public function test_grouped_block_item_leaves_the_content_alone( $content, $context ): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->justReturn( false );

		$instance = null === $context ? null : new \WP_Block( array(), $context );

		$this->assertSame( $content, $list_tracking->grouped_product_block_item_data( $content, array(), $instance ) );
		$this->assertSame( 1, $GLOBALS['gtm4wp_grouped_product_ix'] );
	}

	public function test_grouped_block_item_encodes_a_hostile_product_name(): void {
		$list_tracking = $this->make_list_tracking( array( GTM4WP_OPTION_INTEGRATE_WCTRACKECOMMERCE => true ) );
		Functions\when( 'wc_get_product' )->justReturn(
			$this->make_product(
				array(
					'id'    => 31,
					'title' => '"><script>x&y</script>',
				)
			)
		);

		$out = $list_tracking->grouped_product_block_item_data( '<div></div>', array(), new \WP_Block( array(), array( 'postId' => 31 ) ) );

		// Absent raw, present encoded: the whole payload stays inside one attribute.
		$this->assertStringNotContainsString( '<script>', $out );
		$this->assertSame( 1, preg_match( '/data-gtm4wp_product_data="([^"]*)"><\/span>$/', $out, $m ), 'No attribute break-out.' );
		$item = json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
		$this->assertSame( '"><script>x&y</script>', $item['item_name'] );
	}

	/**
	 * The list-name setters are what give every impression and click its
	 * `item_list_name`, so a wrong or missing one silently mislabels a whole
	 * report in GA4 - and each is a separate WooCommerce hook, so nothing else
	 * covers them. Registered but unasserted until test-review Run 5 (gap T34).
	 *
	 * They all write $woocommerce_loop['listtype'], which the tearDown above now
	 * resets (TS-7).
	 *
	 * @param string $method   The ListTracking method to call.
	 * @param string $expected The list name it must set.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_list_name_setters' )]
	public function test_loop_list_name_setters_label_the_loop( string $method, string $expected ): void {
		$list_tracking = $this->make_list_tracking();

		$list_tracking->$method();

		$this->assertSame( $expected, $GLOBALS['woocommerce_loop']['listtype'] );
	}

	/**
	 * The shortcode-loop setters: method name => list name it must set.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provide_list_name_setters(): array {
		return array(
			'recent'       => array( 'before_recent_products_loop', 'Recent Products' ),
			'sale'         => array( 'before_sale_products_loop', 'Sale Products' ),
			'best selling' => array( 'before_best_selling_products_loop', 'Best Selling Products' ),
			'top rated'    => array( 'before_top_rated_products_loop', 'Top Rated Products' ),
			'featured'     => array( 'before_featured_products_loop', 'Featured Products' ),
			'related'      => array( 'before_related_products_loop', 'Related Products' ),
		);
	}

	/**
	 * The three filter-position setters must label the loop AND return their
	 * argument untouched: they run on woocommerce_related_products_columns /
	 * woocommerce_cross_sells_columns / woocommerce_upsells_columns, where
	 * swallowing the value would change the rendered column count.
	 *
	 * @param string $method   The ListTracking method to call.
	 * @param string $expected The list name it must set.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_passthrough_setters' )]
	public function test_filter_list_name_setters_pass_their_argument_through( string $method, string $expected ): void {
		$list_tracking = $this->make_list_tracking();

		$this->assertSame( 4, $list_tracking->$method( 4 ), 'The filtered value must be returned unchanged.' );
		$this->assertSame( $expected, $GLOBALS['woocommerce_loop']['listtype'] );
	}

	/**
	 * The filter-position setters: method name => list name it must set.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provide_passthrough_setters(): array {
		return array(
			'related'    => array( 'add_related_to_loop', 'Related Products' ),
			'cross-sell' => array( 'add_cross_sell_to_loop', 'Cross-Sell Products' ),
			'upsell'     => array( 'add_upsells_to_loop', 'Upsell Products' ),
		);
	}

	/**
	 * Pulls the GA4 item back out of an injected .gtm4wp_productdata span.
	 *
	 * The JSON is esc_attr()'d into an HTML attribute, so it has to come back
	 * through the entity decode before json_decode sees it.
	 *
	 * @param string $html Markup containing exactly one product-data attribute.
	 * @return array<string, mixed> The decoded GA4 item.
	 */
	private function decode_product_data( string $html ): array {
		$this->assertSame(
			1,
			preg_match( '/data-gtm4wp_product_data="([^"]*)"/', $html, $matches ),
			'Exactly one product-data attribute expected in the markup.'
		);

		$decoded = json_decode( html_entity_decode( $matches[1], ENT_QUOTES ), true );
		$this->assertIsArray( $decoded, 'The product-data attribute must hold a JSON object.' );

		return $decoded;
	}

	/**
	 * Renders one classic-loop product item and returns its markup.
	 *
	 * @param ListTracking $list_tracking The instance under test.
	 * @return string The echoed hidden span.
	 */
	private function render_shop_loop_item( ListTracking $list_tracking ): string {
		$GLOBALS['product'] = $this->make_product();
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/product/' );

		ob_start();
		$list_tracking->after_shop_loop_item();

		return (string) ob_get_clean();
	}

	/**
	 * A translator that actually changes the string, so a locale-dependent id
	 * cannot pass as a locale-independent one. Anything derived from the
	 * translated name comes back slugged as "de-...".
	 *
	 * @return void
	 */
	private function stub_translated_locale(): void {
		Functions\when( '__' )->alias( static fn ( $text ) => 'DE ' . $text );
	}

	/**
	 * GA4 keys its list reports on item_list_id, so the id has to be the same on
	 * every language version of a store while the name is translated. Deriving it
	 * from the translated name - which is what the code did before the explicit
	 * literals - gave a German store "de-sale-products" where an English one had
	 * "sale-products", splitting one list into one report per language.
	 *
	 * This is the test that fails if a list literal is dropped and the derivation
	 * comes back.
	 *
	 * @param string             $method The ListTracking setter to call.
	 * @param array<int, mixed>  $args   Arguments that setter needs.
	 * @param string             $name   The untranslated list name.
	 * @param string             $id     The stable id it must report.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_loop_list_identities' )]
	public function test_loop_list_id_is_stable_across_locales( string $method, array $args, string $name, string $id ): void {
		$this->stub_translated_locale();

		$list_tracking = $this->make_list_tracking();
		$list_tracking->$method( ...$args );

		$item = $this->decode_product_data( $this->render_shop_loop_item( $list_tracking ) );

		$this->assertSame( 'DE ' . $name, $item['item_list_name'], 'The name is translated for the visitor...' );
		$this->assertSame( $id, $item['item_list_id'], '...while the id stays the locale-independent literal.' );
	}

	/**
	 * Every list setter, with the name it labels the loop with and the stable id
	 * that name must never be derived from.
	 *
	 * @return array<string, array{0: string, 1: array<int, mixed>, 2: string, 3: string}>
	 */
	public static function provide_loop_list_identities(): array {
		return array(
			'recent'       => array( 'before_recent_products_loop', array(), 'Recent Products', 'recent-products' ),
			'sale'         => array( 'before_sale_products_loop', array(), 'Sale Products', 'sale-products' ),
			'best selling' => array( 'before_best_selling_products_loop', array(), 'Best Selling Products', 'best-selling-products' ),
			'top rated'    => array( 'before_top_rated_products_loop', array(), 'Top Rated Products', 'top-rated-products' ),
			'featured'     => array( 'before_featured_products_loop', array(), 'Featured Products', 'featured-products' ),
			'related'      => array( 'add_related_to_loop', array( 4 ), 'Related Products', 'related-products' ),
			'cross-sell'   => array( 'add_cross_sell_to_loop', array( 4 ), 'Cross-Sell Products', 'cross-sell-products' ),
			'upsell'       => array( 'add_upsells_to_loop', array( 4 ), 'Upsell Products', 'upsell-products' ),
		);
	}

	/**
	 * The two lists nothing sets a loop type for: an unlabelled loop and the
	 * search results page. Same locale rule.
	 *
	 * @return void
	 */
	public function test_unlabelled_and_search_lists_have_stable_ids(): void {
		$this->stub_translated_locale();

		$item = $this->decode_product_data( $this->render_shop_loop_item( $this->make_list_tracking() ) );
		$this->assertSame( 'DE General Product List', $item['item_list_name'] );
		$this->assertSame( 'general-product-list', $item['item_list_id'] );

		Functions\when( 'is_search' )->justReturn( true );

		$item = $this->decode_product_data( $this->render_shop_loop_item( $this->make_list_tracking() ) );
		$this->assertSame( 'DE Search Results', $item['item_list_name'] );
		$this->assertSame( 'search-results', $item['item_list_id'] );
	}

	public function test_grouped_product_list_has_a_stable_id(): void {
		$this->stub_translated_locale();

		$item = $this->decode_product_data(
			(string) $this->make_list_tracking()->grouped_product_list_column_label( '', $this->make_product() )
		);

		$this->assertSame( 'DE Grouped Product Detail Page', $item['item_list_name'] );
		$this->assertSame( 'grouped-product-detail-page', $item['item_list_id'] );
	}

	/**
	 * $woocommerce_loop['listtype'] is a 1.x extension point third party code
	 * writes to name a list of its own. Such a name has no stable id to pair with,
	 * so it keeps deriving one from the name exactly as before - and, crucially,
	 * must never inherit the id of whatever list the plugin labelled last. That
	 * mismatch is the defect this whole change is about, just from the other side.
	 *
	 * @return void
	 */
	public function test_a_third_party_list_name_never_inherits_our_list_id(): void {
		$list_tracking = $this->make_list_tracking();

		// The plugin labels a loop, then something else relabels it mid-flight
		// without clearing our paired identity.
		$list_tracking->before_sale_products_loop();
		$GLOBALS['woocommerce_loop']['listtype'] = 'Bundled Products';

		$item = $this->decode_product_data( $this->render_shop_loop_item( $list_tracking ) );

		$this->assertSame( 'Bundled Products', $item['item_list_name'] );
		$this->assertSame( 'bundled-products', $item['item_list_id'], 'The id must follow the name that is actually reported.' );
		$this->assertNotSame( 'sale-products', $item['item_list_id'] );
	}

	public function test_reset_loop_clears_the_list_name_and_returns_the_query(): void {
		// Hooked to loop_end / the shortcode after-hooks: without the reset, the
		// NEXT loop on the page inherits the previous loop's list name and every
		// impression in it is attributed to the wrong list.
		$list_tracking = $this->make_list_tracking();
		$list_tracking->before_sale_products_loop();
		$this->assertSame( 'Sale Products', $GLOBALS['woocommerce_loop']['listtype'] );

		$query = new \stdClass();

		$this->assertSame( $query, $list_tracking->reset_loop( $query ), 'The query must be returned unchanged.' );
		$this->assertSame( '', $GLOBALS['woocommerce_loop']['listtype'], 'The list name must not leak into the next loop.' );
		// T50: the identity key is reset alongside the name. The name-match guard
		// in after_shop_loop_item() would neutralize a stale identity anyway, but
		// this is the reset's own contract - both keys, together.
		$this->assertNull( $GLOBALS['woocommerce_loop']['gtm4wp_list_identity'], 'The resolved list identity must be cleared with the name.' );
	}

	public function test_reset_loop_without_an_argument_returns_null(): void {
		// It is hooked as an action too (loop_end passes nothing).
		$this->assertNull( $this->make_list_tracking()->reset_loop() );
		$this->assertSame( '', $GLOBALS['woocommerce_loop']['listtype'] );
		$this->assertNull( $GLOBALS['woocommerce_loop']['gtm4wp_list_identity'] );
	}
}
