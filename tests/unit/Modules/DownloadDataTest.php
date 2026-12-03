<?php
/**
 * Unit tests for the Easy Digital Downloads DownloadData builder.
 *
 * @package GTM4WP
 */

namespace GTM4WP\Tests\unit\Modules;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use GTM4WP\Ecommerce\Helpers as EcommerceHelpers;
use GTM4WP\Modules\EasyDigitalDownloads\DownloadData;
use GTM4WP\Modules\EasyDigitalDownloads\EasyDigitalDownloadsModule;
use GTM4WP\Options\Options;
use GTM4WP\Tests\unit\TestCase;

require_once __DIR__ . '/edd-stubs.php';

/**
 * Covers the GA4 item / order / purchase array mapping of the EDD
 * integration with stubbed EDD objects.
 */
final class DownloadDataTest extends TestCase {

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

		Functions\when( 'wp_get_post_terms' )->justReturn( array() );
		Functions\when( 'yoast_get_primary_term_id' )->justReturn( false );
		Functions\when( 'get_term' )->justReturn( null );
		Functions\when( 'get_term_parents_list' )->justReturn( '' );
		Functions\when( 'sanitize_title' )->alias(
			static fn ( $title ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ), '-' ) )
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $value ) => trim( (string) $value ) );

		Functions\when( 'edd_get_download_sku' )->justReturn( false );
		// EDD 3.3.5's unfiltered list (U195).
		Functions\when( 'edd_get_complete_order_statuses' )->justReturn( array( 'publish', 'complete', 'completed', 'partially_refunded', 'revoked', 'refunded' ) );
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

		// Isolate the browser cookies between tests (TS-7).
		unset( $_COOKIE['gtm4wp_orderid_tracked'], $_COOKIE[ EcommerceHelpers::LIST_ATTRIBUTION_COOKIE ] );
	}

	protected function tearDown(): void {
		unset( $_COOKIE['gtm4wp_orderid_tracked'], $_COOKIE[ EcommerceHelpers::LIST_ATTRIBUTION_COOKIE ] );

		parent::tearDown();
	}

	/**
	 * Builds a DownloadData instance with the given stored options.
	 *
	 * @param array<string, mixed> $stored Stored option values.
	 * @return DownloadData
	 */
	private function make_download_data( array $stored = array() ): DownloadData {
		Functions\when( 'get_option' )->justReturn( $stored );

		return new DownloadData( new Options( ( new EasyDigitalDownloadsModule() )->defaults() ) );
	}

	/**
	 * Stubs EDD's tax API at a 20% store-base rate, the way EDD 3.x computes it
	 * (unrounded; the inclusive share is amount - amount / 1.2). U189.
	 *
	 * Both of EDD's cart roundings are modelled (#533): edd_currency_decimal_filter()
	 * before 3.3.6, edd_format_amount( …, 'data' ) from 3.3.6, which uses the
	 * currency's own decimals. EDD_VERSION is defined order-stickily by other
	 * files, so either path may run here; both give $decimals unless a test
	 * sets $data_decimals apart (TS-16).
	 *
	 * @param bool     $prices_include_tax Whether catalogue prices include tax.
	 * @param int      $decimals           The currency's decimals.
	 * @param int|null $data_decimals      Decimals of the 3.3.6+ 'data' rounding, default $decimals.
	 * @return void
	 */
	private function stub_taxes( bool $prices_include_tax, int $decimals = 2, ?int $data_decimals = null ): void {
		$data_decimals ??= $decimals;
		Functions\when( 'edd_format_amount' )->alias(
			static function ( $amount, $with_decimals, $currency, $context ) use ( $data_decimals ) {
				if ( 'data' === $context ) {
					return number_format( round( (float) $amount, $data_decimals ), $data_decimals, '.', '' );
				}

				return number_format( (float) $amount, 2, ',', '.' );
			}
		);
		Functions\when( 'edd_use_taxes' )->justReturn( true );
		Functions\when( 'edd_download_is_tax_exclusive' )->justReturn( false );
		Functions\when( 'edd_get_shop_country' )->justReturn( 'DE' );
		Functions\when( 'edd_get_shop_state' )->justReturn( '' );
		Functions\when( 'edd_get_tax_rate' )->alias(
			static function ( $country, $region, $fallback ) {
				// The store base, never the visitor: no fallback to their address.
				return ( 'DE' === $country && false === $fallback ) ? 0.2 : 0.99;
			}
		);
		Functions\when( 'edd_prices_include_tax' )->justReturn( $prices_include_tax );
		Functions\when( 'edd_currency_decimal_filter' )->justReturn( $decimals );
		Functions\when( 'edd_calculate_tax' )->alias(
			static fn ( $amount, $country, $region, $fallback, $rate ) => $prices_include_tax ? $amount - $amount / ( 1 + $rate ) : $amount * $rate
		);
	}

	/**
	 * Product-surface prices on the purchase basis (#519): the cells, with the
	 * cart's rounding (0.09 inclusive is 0.07 net in EDD's cart too).
	 *
	 * @return array<string, array{0: bool, 1: bool, 2: float, 3: float, 4?: int}>
	 */
	public static function basis_cells(): array {
		return array(
			'exclusive prices, gross basis' => array( false, false, 10.0, 12.0 ),
			'exclusive prices, net basis'   => array( false, true, 10.0, 10.0 ),
			'inclusive prices, gross basis' => array( true, false, 12.0, 12.0 ),
			'inclusive prices, net basis'   => array( true, true, 12.0, 10.0 ),
			'inclusive, tax rounded first'  => array( true, true, 0.09, 0.07 ),
			'no decimals, exclusive gross'  => array( false, false, 1.0, 1.0, 0 ),
		);
	}

	/**
	 * The basis price per cell.
	 *
	 * @param bool  $inclusive   Whether catalogue prices include tax.
	 * @param bool  $exclude_tax The plugin's exclude-tax option.
	 * @param float $amount      Catalogue amount.
	 * @param float $expected    Expected product-surface price.
	 * @param int   $decimals    Currency decimals.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'basis_cells' )]
	public function test_basis_price_matches_the_purchase_basis( bool $inclusive, bool $exclude_tax, float $amount, float $expected, int $decimals = 2 ): void {
		$this->stub_taxes( $inclusive, $decimals );

		$data = $this->make_download_data( array( GTM4WP_OPTION_INTEGRATE_EDDEXCLUDETAX => $exclude_tax ) );

		$this->assertEqualsWithDelta( $expected, $data->basis_price( $amount, 7 ), 0.0001 );
	}

	/**
	 * #533: from EDD 3.3.6 the cart rounds through edd_format_amount( …, 'data' ),
	 * so a zero-decimal currency (KRW: the filter still says 2) is rounded to 0
	 * decimals like the cart: 10000 incl. 10% is 9091 net, not 9090.91.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_basis_price_rounds_like_the_cart_from_edd_3_3_6(): void {
		define( 'EDD_VERSION', '3.7.1.1' );
		$this->stub_taxes( true, 2, 0 );
		Functions\when( 'edd_calculate_tax' )->alias(
			static fn ( $amount, $country, $region, $fallback, $rate ) => $amount - $amount / 1.1
		);

		$data = $this->make_download_data( array( GTM4WP_OPTION_INTEGRATE_EDDEXCLUDETAX => true ) );

		$this->assertEqualsWithDelta( 9091.0, $data->basis_price( 10000.0, 7 ), 0.0001 );
	}

	/**
	 * #533, the other side of the gate: before 3.3.6 the cart rounds with
	 * edd_currency_decimal_filter(), and 3.3.5's edd_format_amount() knows no
	 * 'data' context (it would format for display, "1,667" read as 1).
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_basis_price_rounds_with_the_decimal_filter_before_edd_3_3_6(): void {
		define( 'EDD_VERSION', '3.3.5' );
		$this->stub_taxes( true, 2, 0 );
		Functions\when( 'edd_calculate_tax' )->alias(
			static fn ( $amount, $country, $region, $fallback, $rate ) => $amount - $amount / 1.1
		);

		$data = $this->make_download_data( array( GTM4WP_OPTION_INTEGRATE_EDDEXCLUDETAX => true ) );

		$this->assertEqualsWithDelta( 9090.91, $data->basis_price( 10000.0, 7 ), 0.0001 );
	}

	/**
	 * #545: the store base rate is resolved once per instance, not per amount
	 * (EDD looks the user's customer record up on every edd_get_tax_rate()).
	 */
	public function test_basis_price_resolves_the_tax_rate_once(): void {
		$this->stub_taxes( false );
		$calls = 0;
		Functions\when( 'edd_get_tax_rate' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return 0.2;
			}
		);

		$data = $this->make_download_data();

		$this->assertEqualsWithDelta( 12.0, $data->basis_price( 10.0, 7 ), 0.0001 );
		$this->assertEqualsWithDelta( 24.0, $data->basis_price( 20.0, 8 ), 0.0001 );
		$this->assertSame( 1, $calls );
	}

	public function test_basis_price_leaves_the_amount_without_taxes_or_for_a_tax_exempt_download(): void {
		$this->stub_taxes( false );
		$data = $this->make_download_data();

		Functions\when( 'edd_download_is_tax_exclusive' )->justReturn( true );
		$this->assertSame( 10.0, $data->basis_price( 10.0, 7 ) );

		Functions\when( 'edd_download_is_tax_exclusive' )->justReturn( false );
		Functions\when( 'edd_use_taxes' )->justReturn( false );
		$this->assertSame( 10.0, $data->basis_price( 10.0, 7 ) );
	}

	public function test_the_product_page_price_is_on_the_purchase_basis(): void {
		$this->stub_taxes( false );

		$item = $this->make_download_data()->process_download( $this->make_download( array( 'price' => 10.0 ) ), array(), 'productdetail' );

		$this->assertEqualsWithDelta( 12.0, $item['price'], 0.0001, 'Exclusive catalogue price, gross basis: the cart and purchase report 12.00 too.' );
	}

	/**
	 * Builds a stubbed download.
	 *
	 * @param array<string, mixed> $data Download data overrides.
	 * @return \EDD_Download
	 */
	private function make_download( array $data = array() ): \EDD_Download {
		return new \EDD_Download(
			array_merge(
				array(
					'id'    => 55,
					'name'  => 'My eBook',
					'price' => 9.99,
				),
				$data
			)
		);
	}

	/**
	 * Builds a stubbed order with one typical order item and a discount.
	 *
	 * @param array<string, mixed> $data Order data overrides.
	 * @return \EDD\Orders\Order
	 */
	private function make_order( array $data = array() ): \EDD\Orders\Order {
		return new \EDD\Orders\Order(
			array_merge(
				array(
					'id'          => 77,
					'status'      => 'complete',
					'currency'    => 'EUR',
					'subtotal'    => 40.0,
					'discount'    => 4.0,
					'tax'         => 2.0,
					'total'       => 38.0,
					'gateway'     => 'stripe',
					'mode'        => 'live',
					'email'       => 'buyer@example.com',
					'customer_id' => 12,
					'payment_key' => 'pk_super_secret_key',
					'items'       => array(
						new \EDD\Orders\Order_Item(
							array(
								'product_id' => 55,
								'quantity'   => 2,
								'subtotal'   => 40.0,
								'discount'   => 4.0,
								'tax'        => 2.0,
								'total'      => 38.0,
								'price_id'   => null,
							)
						),
					),
					'adjustments' => array(
						new \EDD\Orders\Order_Adjustment(
							array(
								'type'        => 'discount',
								'description' => 'SAVE10',
							)
						),
					),
				),
				$data
			)
		);
	}

	public function test_non_download_returns_false(): void {
		$download_data = $this->make_download_data();

		$this->assertFalse( $download_data->process_download( null, array(), 'productdetail' ) );
		$this->assertFalse( $download_data->process_download( 'not a download', array(), 'productdetail' ) );
	}

	public function test_item_array_contains_core_fields(): void {
		Functions\when( 'edd_get_download_sku' )->justReturn( 'EBOOK-1' );

		$item = $this->make_download_data()->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( 55, $item['internal_id'] );
		$this->assertSame( '55', $item['item_id'], 'Without the use-SKU option the id stays the download id.' );
		$this->assertSame( 'EBOOK-1', $item['sku'] );
		$this->assertSame( 'My eBook', $item['item_name'] );
		$this->assertSame( 9.99, $item['price'] );
		$this->assertSame( 'retail', $item['google_business_vertical'] );
		$this->assertSame( '55', $item['id'], 'The Google Ads remarketing id field defaults to "id" carrying the item id.' );
		$this->assertArrayNotHasKey( 'item_variant', $item, 'A fixed-price download has no variant.' );
	}

	public function test_use_sku_option_switches_the_ids_and_prefix_applies(): void {
		Functions\when( 'edd_get_download_sku' )->justReturn( 'EBOOK-1' );

		$item = $this->make_download_data(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDUSESKU       => true,
				GTM4WP_OPTION_INTEGRATE_EDDPRODIDPREFIX => 'edd_',
			)
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( 'EBOOK-1', $item['item_id'] );
		$this->assertSame( 'edd_EBOOK-1', $item['id'], 'The remarketing id carries the configured feed prefix.' );
	}

	public function test_unset_sku_falls_back_to_the_download_id(): void {
		// edd_get_download_sku() returns '-' when SKUs are disabled/unset.
		Functions\when( 'edd_get_download_sku' )->justReturn( '-' );

		$item = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDUSESKU => true )
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( '55', $item['item_id'] );
		$this->assertSame( 55, $item['sku'] );
	}

	public function test_variable_prices_use_the_lowest_option_without_a_selection(): void {
		Functions\when( 'edd_get_lowest_price_option' )->justReturn( 5.0 );

		$item = $this->make_download_data()->process_download(
			$this->make_download( array( 'has_variable_prices' => true ) ),
			array(),
			'productdetail'
		);

		$this->assertSame( 5.0, $item['price'] );
		$this->assertArrayNotHasKey( 'item_variant', $item, 'No option selected means no variant.' );
	}

	public function test_selected_price_option_sets_price_and_item_variant(): void {
		Functions\when( 'edd_get_price_option_amount' )->justReturn( 15.0 );
		Functions\when( 'edd_get_variable_prices' )->justReturn(
			array(
				2 => array(
					'name'   => 'Professional',
					'amount' => 15.0,
				),
			)
		);

		$item = $this->make_download_data()->process_download(
			$this->make_download( array( 'has_variable_prices' => true ) ),
			array(),
			'cart',
			null,
			2
		);

		$this->assertSame( 15.0, $item['price'] );
		$this->assertSame( 'Professional', $item['item_variant'], 'The price option name becomes the GA4 item_variant.' );
	}

	// ------------------------------------------------------------------
	// Master-language download consolidation (#145), mirroring the
	// WooCommerce ProductData tests: with the option on, the GA4 item
	// identity/text is built from the download's default-language
	// equivalent. WPML only here: a Brain Monkey stub of pll_* defines the
	// function process-wide (TS-16), and the resolver's Polylang branch is
	// already pinned in DefaultLanguageTest.
	// ------------------------------------------------------------------

	/**
	 * Activates WPML for a test: registers the wpml_current_language filter
	 * (DefaultLanguage::is_active() detection) and maps wpml_object_id /
	 * wpml_default_language.
	 *
	 * @param array<int, int> $map Current-language id => default-language id.
	 * @return void
	 */
	private function activate_wpml( array $map ): void {
		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $id ) use ( $map ) {
				return $map[ (int) $id ] ?? $id;
			}
		);
	}

	public function test_master_language_off_keeps_the_current_download_values(): void {
		// Opt-in gate: with the option OFF, even with WPML active and a master
		// translation available, the current (translated) download is reported.
		$this->activate_wpml( array( 55 => 100 ) );

		$item = $this->make_download_data()->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( '55', $item['item_id'] );
		$this->assertSame( 'My eBook', $item['item_name'] );
	}

	public function test_master_language_resolves_the_item_identity_via_wpml(): void {
		$this->activate_wpml( array( 55 => 100 ) );
		Functions\when( 'edd_get_download' )->alias(
			static fn ( $id ) => 100 === (int) $id
				? new \EDD_Download(
					array(
						'id'    => 100,
						'name'  => 'Master eBook',
						'price' => 9.99,
					)
				)
				: null
		);
		Functions\when( 'edd_get_download_sku' )->alias(
			static fn ( $id ) => 100 === (int) $id ? 'EBOOK-MASTER' : 'EBOOK-DE'
		);
		Functions\when( 'wp_get_post_terms' )->alias(
			static fn ( $id ) => 100 === (int) $id
				? array( (object) array( 'name' => 'Master Cat', 'term_id' => 5 ) ) // phpcs:ignore
				: array()
		);

		$item = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDMASTERLANGUAGE => true )
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( '100', $item['item_id'], 'GA4 groups items by item_id, so the id must resolve to the master download.' );
		$this->assertSame( 'Master eBook', $item['item_name'] );
		$this->assertSame( 'EBOOK-MASTER', $item['sku'] );
		$this->assertSame( 'Master Cat', $item['item_category'] );
		$this->assertSame( 55, $item['internal_id'], 'The internal bookkeeping id stays the rendered (current-language) download.' );
		$this->assertSame( 9.99, $item['price'], 'The price stays per language.' );
	}

	/**
	 * Same as the WooCommerce case (U212): WPML returns the master download's
	 * terms in the page language unless the read runs in the default language.
	 * wp_get_post_terms() here models that adjustment.
	 */
	public function test_master_language_term_reads_run_in_the_default_language_under_wpml_id_adjustment(): void {
		$lang = (object) array( 'current' => 'de' );
		add_filter( 'wpml_current_language', static fn () => $lang->current );
		Filters\expectApplied( 'wpml_current_language' )->zeroOrMoreTimes()->andReturnUsing( static fn () => $lang->current );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static fn ( $id ) => 55 === (int) $id ? 100 : $id
		);
		\Brain\Monkey\Actions\expectDone( 'wpml_switch_language' )->zeroOrMoreTimes()->whenHappen(
			static function ( $to ) use ( $lang ) {
				$lang->current = $to;
			}
		);
		Functions\when( 'edd_get_download' )->alias(
			static fn ( $id ) => 100 === (int) $id
				? new \EDD_Download(
					array(
						'id'    => 100,
						'name'  => 'Master eBook',
						'price' => 9.99,
					)
				)
				: null
		);
		Functions\when( 'wp_get_post_terms' )->alias(
			static function ( $id, $taxonomy ) use ( $lang ) {
				$prefix = 'en' === $lang->current ? 'Master' : 'Translated';
				if ( 'download_tag' === $taxonomy ) {
					return array( (object) array( 'name' => $prefix . ' Brand' ) ); // phpcs:ignore
				}
				return array( (object) array( 'name' => $prefix . ' Cat', 'term_id' => 5 ) ); // phpcs:ignore
			}
		);

		$item = $this->make_download_data(
			array(
				GTM4WP_OPTION_INTEGRATE_EDDMASTERLANGUAGE => true,
				GTM4WP_OPTION_INTEGRATE_EDDBRANDTAXONOMY  => 'download_tag',
			)
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( 'Master Cat', $item['item_category'] );
		$this->assertSame( 'Master Brand', $item['item_brand'] );
		$this->assertSame( 'de', $lang->current, 'The page language must be restored.' );
	}

	/**
	 * The documented gtm4wp_master_language_post_id filter alone drives the
	 * resolution with no WPML/Polylang. Own process: a leaked pll_* stub would
	 * make DefaultLanguage::is_active() true and hide a restored gate (TS-16).
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_master_language_filter_resolves_without_a_multilingual_plugin(): void {
		Filters\expectApplied( 'gtm4wp_master_language_post_id' )->zeroOrMoreTimes()->andReturnUsing(
			static fn ( $resolved, $id ) => 55 === (int) $id ? 100 : $resolved
		);
		Functions\when( 'edd_get_download' )->alias(
			static fn ( $id ) => 100 === (int) $id
				? new \EDD_Download(
					array(
						'id'    => 100,
						'name'  => 'Master eBook',
						'price' => 9.99,
					)
				)
				: null
		);

		$item = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDMASTERLANGUAGE => true )
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( '100', $item['item_id'], 'A third-party multilingual plugin resolves through the filter alone.' );
		$this->assertSame( 'Master eBook', $item['item_name'] );
		$this->assertSame( 55, $item['internal_id'] );
	}

	public function test_master_language_variant_reads_the_master_price_option_with_fallback(): void {
		$this->activate_wpml( array( 55 => 100 ) );
		Functions\when( 'edd_get_price_option_amount' )->justReturn( 15.0 );
		Functions\when( 'edd_get_variable_prices' )->alias(
			static fn ( $id ) => 100 === (int) $id
				? array( 2 => array( 'name' => 'Master option', 'amount' => 15.0 ) ) // phpcs:ignore
				: array(
					2 => array( 'name' => 'Current option', 'amount' => 15.0 ), // phpcs:ignore
					3 => array( 'name' => 'Current only', 'amount' => 20.0 ), // phpcs:ignore
				)
		);

		$download_data = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDMASTERLANGUAGE => true )
		);
		$download      = $this->make_download( array( 'has_variable_prices' => true ) );

		$item = $download_data->process_download( $download, array(), 'cart', null, 2 );
		$this->assertSame( 'Master option', $item['item_variant'], 'The variant name comes from the master download at the same price id.' );

		// The master download has no option 3, so the current-language name
		// survives (translations can differ in option count).
		$item = $download_data->process_download( $download, array(), 'cart', null, 3 );
		$this->assertSame( 'Current only', $item['item_variant'] );
	}

	public function test_flights_vertical_uses_the_destination_id_field(): void {
		$item = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDBUSINESSVERTICAL => 'flights' )
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( 'flights', $item['google_business_vertical'] );
		$this->assertArrayHasKey( 'destination', $item );
		$this->assertArrayNotHasKey( 'id', $item );
	}

	public function test_item_list_id_is_derived_from_the_list_name(): void {
		$item = $this->make_download_data()->process_download(
			$this->make_download(),
			array( 'item_list_name' => 'Downloads List' ),
			'productlist'
		);

		$this->assertSame( 'downloads-list', $item['item_list_id'] );
	}

	public function test_cart_item_price_id_reads_the_item_number_options(): void {
		$this->assertSame(
			3,
			DownloadData::cart_item_price_id(
				array( 'item_number' => array( 'options' => array( 'price_id' => '3' ) ) )
			)
		);
		$this->assertNull( DownloadData::cart_item_price_id( array() ) );
	}

	public function test_cart_line_attributes_follow_the_tax_setting(): void {
		$line = array(
			'quantity' => 2,
			'price'    => 42.0,
			'tax'      => 2.0,
			'discount' => 4.0,
		);

		$attributes = $this->make_download_data()->cart_line_attributes( $line );
		$this->assertSame( 21.0, $attributes['price'], 'Tax stays included by default.' );
		$this->assertSame( 2.0, $attributes['discount'] );

		$attributes = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDEXCLUDETAX => true )
		)->cart_line_attributes( $line );
		$this->assertSame( 20.0, $attributes['price'], 'Excluding tax removes the line tax from the per-unit price.' );
	}

	public function test_order_items_map_quantity_price_and_discount(): void {
		$items = $this->make_download_data()->process_order_items( $this->make_order() );

		$this->assertCount( 1, $items );
		$this->assertSame( 19.0, $items[0]['price'], 'Per-unit price = line total / quantity, tax included by default.' );
		$this->assertSame( 2, $items[0]['quantity'] );
		$this->assertSame( 2.0, $items[0]['discount'] );
		$this->assertArrayNotHasKey( 'internal_id', $items[0], 'The internal id must never reach the data layer.' );
	}

	public function test_order_items_respect_the_exclude_tax_option(): void {
		$items = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDEXCLUDETAX => true )
		)->process_order_items( $this->make_order() );

		$this->assertSame( 18.0, $items[0]['price'], '(total - tax) / quantity when tax is excluded.' );
	}

	public function test_order_item_filter_can_exclude_a_line(): void {
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_EDD_ORDER_ITEM )->andReturn( false );

		$this->assertSame( array(), $this->make_download_data()->process_order_items( $this->make_order() ) );
	}

	/**
	 * #593: a purchase line the item filter did not return as a non-empty array
	 * is left out; true or a string used to stop the page. Warnings promoted.
	 */
	public function test_a_purchase_line_the_item_filter_returns_no_item_for_is_left_out(): void {
		$return = null;
		Filters\expectApplied( GTM4WP_WPFILTER_EEC_ITEM_WITH_SOURCE )->andReturnUsing(
			static function () use ( &$return ) {
				return $return;
			}
		);

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $errno, string $errstr ): bool {
				throw new \ErrorException( $errstr, 0, $errno ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);

		try {
			foreach ( array( true, 1, 'x', null, false, array() ) as $return ) {
				$label = var_export( $return, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				$this->assertSame( array(), $this->make_download_data()->process_order_items( $this->make_order() ), $label );
			}
		} finally {
			restore_error_handler();
		}
	}

	public function test_purchase_datalayer_core_fields(): void {
		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDTRANSACTIONIDPREFIX => 'store1-' )
		)->get_purchase_datalayer( $this->make_order() );

		$this->assertSame( 'purchase', $data_layer['event'] );
		$this->assertSame( 'EUR', $data_layer['ecommerce']['currency'] );
		$this->assertSame( 'store1-77', $data_layer['ecommerce']['transaction_id'] );
		$this->assertSame( 38.0, $data_layer['ecommerce']['value'] );
		$this->assertSame( 2.0, $data_layer['ecommerce']['tax'] );
		$this->assertSame( 'SAVE10', $data_layer['ecommerce']['coupon'], 'Discount codes come from the discount-type order adjustments.' );
		$this->assertCount( 1, $data_layer['ecommerce']['items'] );
		$this->assertArrayNotHasKey( 'user_data', $data_layer, 'No Enhanced Conversions block unless customer data is enabled.' );
	}

	public function test_purchase_datalayer_excludes_tax_when_configured(): void {
		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDEXCLUDETAX => true )
		)->get_purchase_datalayer( $this->make_order() );

		$this->assertSame( 36.0, $data_layer['ecommerce']['value'] );
	}

	public function test_purchase_datalayer_adds_hashed_user_data_when_customer_data_enabled(): void {
		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer(
			$this->make_order(
				array(
					'address' => array(
						'first_name' => 'Jane',
						'country'    => 'HU',
					),
				)
			)
		);

		$this->assertSame( hash( 'sha256', 'buyer@example.com' ), $data_layer['user_data']['sha256_email_address'] );
		$this->assertSame( hash( 'sha256', 'jane' ), $data_layer['user_data']['address']['sha256_first_name'] );
		$this->assertSame( 'HU', $data_layer['user_data']['address']['country'] );
		$this->assertArrayNotHasKey( 'sha256_phone_number', $data_layer['user_data'], 'Without stored phone meta the key must be absent.' );
	}

	public function test_purchase_datalayer_hashes_a_phone_stored_by_a_checkout_field_extension(): void {
		// The de-facto community storage (EDD's own documented checkout-phone
		// recipe): the 'phone' entry of the legacy payment meta array. The
		// number is normalized to E.164 against the order country first.
		Functions\when( 'edd_get_payment_meta' )->justReturn( array( 'phone' => '06 20 123 4567' ) );

		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer(
			$this->make_order(
				array( 'address' => array( 'country' => 'HU' ) )
			)
		);

		$this->assertSame(
			hash( 'sha256', '+36201234567' ),
			$data_layer['user_data']['sha256_phone_number']
		);
	}

	/**
	 * U119 drift (found 2026-09-01 against EDD 3.7.0): EDD core has shipped an
	 * opt-in checkout Phone field since 3.3.8 that stores the number as order
	 * meta '_edd_phone' - a key this module never read, so on such stores the
	 * hashed phone silently vanished from Enhanced Conversions. Pins the read
	 * priority with a key-aware stub: EDD's own storage first, the community
	 * 'phone' order meta second.
	 */
	public function test_purchase_datalayer_phone_reads_edd_cores_own_field_first(): void {
		Functions\when( 'edd_get_order_meta' )->alias(
			static fn ( $order_id, $key ) => '_edd_phone' === $key ? '06 30 999 8877' : '+49 30 12345678'
		);
		Functions\when( 'edd_get_payment_meta' )->justReturn( array( 'phone' => '+1 201 555 0123' ) );

		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer(
			$this->make_order(
				array( 'address' => array( 'country' => 'HU' ) )
			)
		);

		$this->assertSame(
			hash( 'sha256', '+36309998877' ),
			$data_layer['user_data']['sha256_phone_number'],
			'EDD core\'s own _edd_phone storage must win over the community conventions.'
		);
	}

	/**
	 * The community 'phone' order meta stays reachable when EDD core's own
	 * field is absent (the pre-3.3.8 recipe sites).
	 */
	public function test_purchase_datalayer_phone_falls_back_to_the_community_order_meta(): void {
		Functions\when( 'edd_get_order_meta' )->alias(
			static fn ( $order_id, $key ) => '_edd_phone' === $key ? '' : '06 20 123 4567'
		);

		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer(
			$this->make_order(
				array( 'address' => array( 'country' => 'HU' ) )
			)
		);

		$this->assertSame(
			hash( 'sha256', '+36201234567' ),
			$data_layer['user_data']['sha256_phone_number']
		);
	}

	public function test_purchase_datalayer_phone_prefers_order_meta_and_honours_the_filter(): void {
		Functions\when( 'edd_get_order_meta' )->justReturn( '+49 30 12345678' );
		Functions\when( 'edd_get_payment_meta' )->justReturn( array( 'phone' => '+1 201 555 0123' ) );

		// Site code gets the last word through the public filter.
		Filters\expectApplied( GTM4WP_WPFILTER_EDD_ORDER_PHONE )
			->once()
			->with( '+49 30 12345678', \Mockery::type( \EDD\Orders\Order::class ) )
			->andReturn( '+36 20 123 4567' );

		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer( $this->make_order() );

		$this->assertSame(
			hash( 'sha256', '+36201234567' ),
			$data_layer['user_data']['sha256_phone_number']
		);
	}

	public function test_purchase_datalayer_omits_a_phone_that_cannot_be_normalized(): void {
		// Both directions (TS-2): an unplaceable number costs the phone key
		// only, never the rest of the user_data block.
		Functions\when( 'edd_get_payment_meta' )->justReturn( array( 'phone' => 'n/a' ) );

		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer( $this->make_order() );

		$this->assertArrayNotHasKey( 'sha256_phone_number', $data_layer['user_data'] );
		$this->assertSame( hash( 'sha256', 'buyer@example.com' ), $data_layer['user_data']['sha256_email_address'] );
	}

	public function test_purchase_datalayer_omits_an_email_hash_that_folds_away_to_nothing(): void {
		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer(
			$this->make_order(
				array(
					'email'   => '+shopping@gmail.com',
					'address' => array(
						'first_name' => 'John',
						'country'    => 'US',
					),
				)
			)
		);

		$user_data = $data_layer['user_data'] ?? null;

		$this->assertIsArray( $user_data );
		// Both directions (TS-2): the key is gone, not merely falsy, and the rest
		// of the block still ships - an unusable email must not cost the order its
		// other identifiers.
		$this->assertArrayNotHasKey( 'sha256_email_address', $user_data );
		$this->assertNotSame( '', $user_data['sha256_email_address'] ?? 'absent' );
		$this->assertSame( hash( 'sha256', 'john' ), $user_data['address']['sha256_first_name'] );
	}

	/**
	 * The same address at any other domain is a real, separate mailbox and must
	 * still be hashed - the guard above must not turn into "drop tagged emails".
	 *
	 * @return void
	 */
	public function test_purchase_datalayer_keeps_a_tagged_email_outside_gmail(): void {
		$data_layer = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDCUSTOMERDATA => true )
		)->get_purchase_datalayer(
			$this->make_order( array( 'email' => '+shopping@example.com' ) )
		);

		$this->assertSame(
			hash( 'sha256', '+shopping@example.com' ),
			$data_layer['user_data']['sha256_email_address']
		);
	}

	public function test_raw_order_datalayer_never_exposes_the_payment_key(): void {
		$download_data = $this->make_download_data();
		$order         = $this->make_order();

		$order_data = $download_data->get_raw_order_datalayer( $order, $download_data->process_order_items( $order ) );

		$this->assertSame( '77', (string) $order_data['attributes']['order_number'] );
		$this->assertSame( 'stripe', $order_data['attributes']['payment_method'] );
		$this->assertSame( 'buyer@example.com', $order_data['customer']['billing']['email'] );

		// The payment key authorizes viewing the receipt; the data layer is
		// readable by every tag on the page, so the key must never appear -
		// neither as a field nor as a value anywhere in the structure.
		$serialized = (string) wp_json_encode( $order_data );
		$this->assertStringNotContainsString( 'pk_super_secret_key', $serialized );
		$this->assertStringNotContainsString( 'payment_key', $serialized );
	}

	/**
	 * The EDD orderData uses the WooCommerce key names, so the "Order Data -"
	 * variables of the GTM4WP container template read both stores. Pins the
	 * paths the template reads and that the pre-alignment names are gone.
	 *
	 * @return void
	 */
	public function test_raw_order_datalayer_uses_the_woocommerce_key_names(): void {
		Functions\when( 'edd_get_order_meta' )->alias(
			static fn ( $order_id, $key ) => '_edd_phone' === $key ? '030 12345678' : ''
		);

		$download_data = $this->make_download_data();
		$order         = $this->make_order(
			array(
				'date_created' => '2026-10-01 08:30:00',
				'address'      => array(
					'first_name' => 'John',
					'country'    => 'DE',
				),
			)
		);

		$order_data = $download_data->get_raw_order_datalayer( $order, $download_data->process_order_items( $order ) );

		$this->assertSame( '2026-10-01T08:30:00+00:00', $order_data['attributes']['date'] );
		$this->assertSame( 4.0, $order_data['totals']['total_discount'] );
		$this->assertSame( 4.0, $order_data['totals']['discount_total'] );
		$this->assertSame( 2.0, $order_data['totals']['total_tax'] );
		$this->assertSame( 2.0, $order_data['totals']['cart_tax'] );
		$this->assertSame( 38.0, $order_data['totals']['total'] );
		$this->assertSame( 12, $order_data['customer']['id'] );

		$billing = $order_data['customer']['billing'];
		$this->assertSame( hash( 'sha256', 'buyer@example.com' ), $billing['email_hash'] );
		$this->assertSame( hash( 'sha256', 'john' ), $billing['first_name_hash'] );
		$this->assertSame( 'DE', $billing['country'] );
		$this->assertSame( '030 12345678', $billing['phone'] );
		$this->assertSame( hash( 'sha256', '+493012345678' ), $billing['phone_hash'] );

		$this->assertArrayNotHasKey( 'payment_gateway', $order_data['attributes'] );
		$this->assertArrayNotHasKey( 'discount', $order_data['totals'] );
		$this->assertArrayNotHasKey( 'tax', $order_data['totals'] );
		$this->assertArrayNotHasKey( 'email', $order_data['customer'] );
	}

	/**
	 * Every path, not a sample: ProductDataTest pins the WooCommerce side against
	 * the same list (T131).
	 *
	 * @return void
	 */
	public function test_raw_order_datalayer_key_paths_match_the_shared_store_contract(): void {
		$download_data = $this->make_download_data();
		$order         = $this->make_order();

		$order_data = $download_data->get_raw_order_datalayer( $order, $download_data->process_order_items( $order ) );

		$this->assertSame( OrderDataKeys::expected( OrderDataKeys::EDD_ONLY ), OrderDataKeys::paths( $order_data ) );
	}

	/**
	 * An unparseable creation date is passed through as stored, not dropped
	 * (T137i). EDD's own dates are UTC, so a parseable one is true UTC.
	 *
	 * @return void
	 */
	public function test_raw_order_datalayer_passes_an_unparseable_date_through(): void {
		$download_data = $this->make_download_data();
		$order         = $this->make_order( array( 'date_created' => 'not a date' ) );

		$order_data = $download_data->get_raw_order_datalayer( $order, $download_data->process_order_items( $order ) );

		$this->assertSame( 'not a date', $order_data['attributes']['date'] );
	}

	public function test_raw_order_datalayer_passes_customer_and_coupon_values_raw(): void {
		// TS-11 raw-passthrough contract: these values feed the shared
		// hex-flag wp_json_encode() sink, which escapes once and correctly for
		// the inline-script context. With the escape stubs installed (real
		// htmlspecialchars), a re-introduced esc_js()/esc_attr() pre-escape
		// (the finding-#12 / RI-4 corruption class) fails the assertSame.
		Functions\stubEscapeFunctions();

		// Break-out characters via \xNN so no literal <, " or & appears in the
		// test source (TC-2 corollary): A&"<B and SAVE&"<10.
		$hostile_name   = "A\x26\x22\x3CB";
		$hostile_coupon = "SAVE\x26\x22\x3C10";

		$download_data = $this->make_download_data();
		$order         = $this->make_order(
			array(
				'address'     => array(
					'first_name' => $hostile_name,
					'city'       => $hostile_name,
				),
				'adjustments' => array(
					new \EDD\Orders\Order_Adjustment(
						array(
							'type'        => 'discount',
							'description' => $hostile_coupon,
						)
					),
				),
			)
		);

		$order_data = $download_data->get_raw_order_datalayer( $order, $download_data->process_order_items( $order ) );

		$this->assertSame( $hostile_name, $order_data['customer']['billing']['first_name'] );
		$this->assertSame( $hostile_name, $order_data['customer']['billing']['city'] );
		$this->assertSame( $hostile_coupon, $order_data['attributes']['coupons'] );

		foreach ( array( $order_data['customer']['billing']['first_name'], $order_data['attributes']['coupons'] ) as $value ) {
			$this->assertStringNotContainsString( '&amp;', $value );
			$this->assertStringNotContainsString( '&quot;', $value );
			$this->assertStringNotContainsString( '&lt;', $value );
		}
	}

	public function test_business_vertical_falls_back_to_retail_for_an_invalid_stored_value(): void {
		// TS-5 sibling of the valid-value cases: an unknown stored vertical
		// (a typo, or a value removed from the upstream list) must degrade to
		// the GA4 default instead of leaking an invalid vertical into items.
		$item = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDBUSINESSVERTICAL => 'not-a-vertical' )
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( 'retail', $item['google_business_vertical'] );
	}

	public function test_status_gate_defaults_include_pending_arrivals(): void {
		$download_data = $this->make_download_data();

		// Offsite gateways can land the buyer on the confirmation page while the
		// order is still pending, so the lenient default counts it once, there;
		// a caller that does not say it is on that page gets no pending (#546).
		$this->assertTrue( $download_data->is_order_status_trackable( $this->make_order( array( 'status' => 'pending' ) ), true ) );
		$this->assertFalse( $download_data->is_order_status_trackable( $this->make_order( array( 'status' => 'pending' ) ) ) );
		$this->assertTrue( $download_data->is_order_status_trackable( $this->make_order( array( 'status' => 'processing' ) ) ) );
		$this->assertTrue( $download_data->is_order_status_trackable( $this->make_order( array( 'status' => 'complete' ) ) ) );

		$this->assertFalse( $download_data->is_order_status_trackable( $this->make_order( array( 'status' => 'failed' ) ) ) );
		$this->assertFalse( $download_data->is_order_status_trackable( $this->make_order( array( 'status' => 'refunded' ) ) ) );
	}

	public function test_status_gate_honors_a_custom_list_and_the_empty_fallback(): void {
		$strict = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDPURCHASESTATUSES => array( 'complete' ) )
		);
		$this->assertTrue( $strict->is_order_status_trackable( $this->make_order( array( 'status' => 'complete' ) ) ) );
		$this->assertFalse( $strict->is_order_status_trackable( $this->make_order( array( 'status' => 'pending' ) ) ) );

		// An empty list falls back to "anything but failed" so a misconfiguration
		// can never silently disable all purchase tracking.
		$empty = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDPURCHASESTATUSES => array() )
		);
		$this->assertTrue( $empty->is_order_status_trackable( $this->make_order( array( 'status' => 'refunded' ) ) ) );
		$this->assertFalse( $empty->is_order_status_trackable( $this->make_order( array( 'status' => 'failed' ) ) ) );
		$this->assertTrue( $empty->is_order_status_trackable( $this->make_order( array( 'status' => 'processing' ) ), true ) );
	}

	public function test_empty_list_counts_only_complete_statuses_off_the_confirmation_page(): void {
		$empty = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDPURCHASESTATUSES => array() )
		);

		// #542: an unpaid order the buyer never confirmed is no purchase.
		foreach ( array( 'abandoned', 'preapproval', 'preapproval_pending', 'cancelled', 'processing', 'on_hold' ) as $status ) {
			$this->assertFalse( $empty->is_order_status_trackable( $this->make_order( array( 'status' => $status ) ) ), $status );
		}
		foreach ( array( 'complete', 'partially_refunded', 'revoked', 'refunded' ) as $status ) {
			$this->assertTrue( $empty->is_order_status_trackable( $this->make_order( array( 'status' => $status ) ) ), $status );
		}

		// EDD's own (filtered) list decides, not a copy of it.
		Functions\when( 'edd_get_complete_order_statuses' )->justReturn( array( 'on_hold' ) );
		$this->assertTrue( $empty->is_order_status_trackable( $this->make_order( array( 'status' => 'on_hold' ) ) ) );
		$this->assertFalse( $empty->is_order_status_trackable( $this->make_order( array( 'status' => 'complete' ) ) ) );
	}

	public function test_already_tracked_via_order_meta(): void {
		Functions\when( 'edd_get_order_meta' )->justReturn( 1 );

		$this->assertTrue( $this->make_download_data()->is_purchase_already_tracked( $this->make_order() ) );
	}

	public function test_already_tracked_via_the_browser_cookie(): void {
		$download_data = $this->make_download_data();

		$_COOKIE['gtm4wp_orderid_tracked'] = '77';
		$this->assertTrue( $download_data->is_purchase_already_tracked( $this->make_order() ) );

		// The browser guard stores the order NUMBER, which differs from the id
		// when sequential order numbers are on - both must match.
		$_COOKIE['gtm4wp_orderid_tracked'] = 'EDD-2001';
		$this->assertTrue( $download_data->is_purchase_already_tracked( $this->make_order( array( 'order_number' => 'EDD-2001' ) ) ) );

		$_COOKIE['gtm4wp_orderid_tracked'] = '999';
		$this->assertFalse( $download_data->is_purchase_already_tracked( $this->make_order() ) );
	}

	public function test_do_not_flag_option_disables_all_tracked_checks_and_the_flag_write(): void {
		Functions\when( 'edd_get_order_meta' )->justReturn( 1 );
		$_COOKIE['gtm4wp_orderid_tracked'] = '77';

		$download_data = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDNOORDERTRACKEDFLAG => true )
		);

		$this->assertFalse( $download_data->is_purchase_already_tracked( $this->make_order() ) );

		// The purchase basis is still frozen (#466); only the tracked flag is skipped.
		$writes = array();
		Functions\when( 'edd_update_order_meta' )->alias(
			static function ( $order_id, $key ) use ( &$writes ) {
				$writes[] = $key;
			}
		);
		$download_data->flag_order_tracked( $this->make_order() );

		$this->assertSame( array( EcommerceHelpers::PURCHASE_BASIS_META ), $writes );
	}

	public function test_list_attribution_merged_from_cookie_in_cart_context(): void {
		// #405: with the opt-in option on, a cart item picks up the list
		// attribution the tracker stored (keyed by download id) on the
		// originating select_item click.
		Functions\when( 'absint' )->alias( static fn ( $value ) => abs( (int) $value ) );
		$_COOKIE[ EcommerceHelpers::LIST_ATTRIBUTION_COOKIE ] = json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			array( 55 => array( 'item_list_name' => 'Summer Sale', 'item_list_id' => 'summer-sale' ) ) // phpcs:ignore
		);

		$download_data = $this->make_download_data( array( GTM4WP_OPTION_INTEGRATE_EDDLISTATTRIBUTION => true ) );
		$item          = $download_data->process_download( $this->make_download(), array(), 'cart' );

		$this->assertSame( 'Summer Sale', $item['item_list_name'] );
		$this->assertSame( 'summer-sale', $item['item_list_id'] );
	}

	public function test_list_attribution_not_merged_when_off_or_in_cacheable_context(): void {
		Functions\when( 'absint' )->alias( static fn ( $value ) => abs( (int) $value ) );
		$_COOKIE[ EcommerceHelpers::LIST_ATTRIBUTION_COOKIE ] = json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			array( 55 => array( 'item_list_name' => 'Summer Sale' ) ) // phpcs:ignore
		);

		// The feature is opt-in: with the option off (default) the cookie is
		// ignored, so a store already doing this in GTM is never
		// double-attributed.
		$item = $this->make_download_data()->process_download( $this->make_download(), array(), 'cart' );
		$this->assertArrayNotHasKey( 'item_list_name', $item, 'With the option off the cookie must be ignored.' );

		// The download-detail context is baked into cacheable page HTML, so it
		// is never enriched server-side; the browser merges it there instead.
		$item = $this->make_download_data( array( GTM4WP_OPTION_INTEGRATE_EDDLISTATTRIBUTION => true ) )
			->process_download( $this->make_download(), array(), 'productdetail' );
		$this->assertArrayNotHasKey( 'item_list_name', $item, 'Cacheable contexts must stay identical for every visitor.' );
	}

	public function test_flag_order_tracked_writes_the_meta(): void {
		$writes = array();
		Functions\when( 'edd_update_order_meta' )->alias(
			static function ( $order_id, $key, $value ) use ( &$writes ) {
				$writes[] = array( $order_id, $key, $value );
			}
		);

		$this->make_download_data( array( GTM4WP_OPTION_INTEGRATE_EDDEXCLUDETAX => true ) )->flag_order_tracked( $this->make_order() );

		// The literals, not the constants: store owners see the tracked key,
		// shared with WC (#364). The basis is frozen first (#466): 38 less 2 tax.
		$this->assertSame(
			array(
				array(
					77,
					'_gtm4wp_purchase_basis',
					array(
						'value'       => 36.0,
						'total'       => 38.0,
						'exclude_tax' => true,
					),
				),
				array( 77, '_ga_tracked', 1 ),
			),
			$writes
		);
	}

	public function test_a_frozen_purchase_basis_is_never_overwritten(): void {
		Functions\when( 'edd_get_order_meta' )->alias(
			static fn ( $order_id, $key ) => EcommerceHelpers::PURCHASE_BASIS_META === $key ? array( 'value' => 1.0 ) : ''
		);
		$writes = array();
		Functions\when( 'edd_update_order_meta' )->alias(
			static function ( $order_id, $key ) use ( &$writes ) {
				$writes[] = $key;
			}
		);

		$this->make_download_data()->flag_order_tracked( $this->make_order() );

		$this->assertSame( array( '_ga_tracked' ), $writes );
	}

	public function test_order_age_gate(): void {
		$download_data = $this->make_download_data();

		$young = $this->make_order( array( 'date_created' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertFalse( $download_data->is_order_older_than_max_age( $young ) );

		$old = $this->make_order( array( 'date_created' => gmdate( 'Y-m-d H:i:s', time() - ( 2 * 3600 ) ) ) );
		$this->assertTrue( $download_data->is_order_older_than_max_age( $old ) );

		$disabled = $this->make_download_data( array( GTM4WP_OPTION_INTEGRATE_EDDORDERMAXAGE => 0 ) );
		$this->assertFalse( $disabled->is_order_older_than_max_age( $old ), 'A 0 max age disables the gate.' );
	}

	/**
	 * Stubs the order count is_new_customer() asks EDD for.
	 *
	 * @param int        $others The count of the customer's other orders.
	 * @param array|null $args   Receives the query arguments.
	 * @return void
	 */
	private function stub_other_orders( int $others, ?array &$args = null ): void {
		Functions\when( 'edd_get_net_order_statuses' )->justReturn( array( 'complete', 'partially_refunded', 'revoked', 'on_hold' ) );
		Functions\when( 'edd_count_orders' )->alias(
			static function ( $query ) use ( $others, &$args ) {
				$args = $query;
				return $others;
			}
		);
	}

	public function test_new_customer_flag(): void {
		$download_data = $this->make_download_data();

		$this->assertTrue( $download_data->is_new_customer( $this->make_order( array( 'customer_id' => 0 ) ) ), 'Guest orders without a customer record report as new.' );

		$this->stub_other_orders( 0, $args );
		$this->assertTrue( $download_data->is_new_customer( $this->make_order() ) );

		// #513: this order is left out by id, whatever its status, and only the
		// statuses EDD counts as sales decide.
		$this->assertSame( 12, $args['customer_id'] ?? null, 'Only this customer\'s orders count; unscoped, every later buyer reads as returning.' );
		$this->assertSame( array( 77 ), $args['id__not_in'] );
		$this->assertSame( 'sale', $args['type'] );
		$this->assertSame( array( 'complete', 'partially_refunded', 'revoked', 'on_hold' ), $args['status__in'] );

		$this->stub_other_orders( 1 );
		$this->assertFalse( $download_data->is_new_customer( $this->make_order( array( 'status' => 'pending' ) ) ), 'A pending repeat order of a returning customer is returning.' );
	}

	public function test_customer_signals_carry_both_key_names(): void {
		$download_data = $this->make_download_data();

		// Google Ads reads the boolean new_customer, GA4 the customer_type
		// string; both vocabularies must ship on every purchase (WooCommerce
		// module parity).
		$this->assertSame(
			array(
				'new_customer'  => true,
				'customer_type' => 'new',
			),
			$download_data->customer_signals( $this->make_order( array( 'customer_id' => 0 ) ) )
		);

		$this->stub_other_orders( 2 );
		$this->assertSame(
			array(
				'new_customer'  => false,
				'customer_type' => 'returning',
			),
			$download_data->customer_signals( $this->make_order() )
		);
	}

	public function test_row_prop_reads_magic_getters_without_isset(): void {
		$order = $this->make_order();

		// The stub (like real EDD rows) implements __get without __isset, so an
		// isset()-based read would wrongly report the property as missing (RI-12).
		$this->assertFalse( isset( $order->gateway ) );
		$this->assertSame( 'stripe', DownloadData::row_prop( $order, 'gateway' ) );
		$this->assertSame( 'fallback', DownloadData::row_prop( $order, 'no_such_prop', 'fallback' ) );
		$this->assertSame( 'fallback', DownloadData::row_prop( null, 'gateway', 'fallback' ) );
	}

	// ------------------------------------------------------------------
	// Term names as they were typed (parity with ProductDataTest): the
	// decode lives in the shared Ecommerce\Helpers, but the EDD ROUTE to it
	// is what this pins - an EDD-specific category branch that stopped going
	// through the helper would otherwise be invisible (TS-18, T96a).
	// ------------------------------------------------------------------

	public function test_download_category_arrives_as_it_was_typed_not_as_wordpress_stored_it(): void {
		Functions\when( 'wp_get_post_terms' )->justReturn(
			array( (object) array( 'name' => 'Shirts &amp; Ties', 'term_id' => 5 ) ) // phpcs:ignore
		);

		$item = $this->make_download_data()->process_download( $this->make_download(), array(), 'productdetail' );

		// Both directions: the typed form is present AND the stored entity is gone.
		$this->assertSame( 'Shirts & Ties', $item['item_category'] );
		$this->assertStringNotContainsString( '&amp;', $item['item_category'] );
	}

	public function test_full_download_category_path_is_decoded_level_by_level(): void {
		Functions\when( 'wp_get_post_terms' )->justReturn(
			array( (object) array( 'name' => 'Ties', 'term_id' => 5 ) ) // phpcs:ignore
		);
		Functions\when( 'get_term_parents_list' )->justReturn( 'Shirts &amp; Ties/Silk &quot;Classic&quot;/' );

		$item = $this->make_download_data(
			array( GTM4WP_OPTION_INTEGRATE_EDDUSEFULLCATEGORYPATH => true )
		)->process_download( $this->make_download(), array(), 'productdetail' );

		$this->assertSame( 'Shirts & Ties', $item['item_category'] );
		$this->assertSame( 'Silk "Classic"', $item['item_category2'] );
		$this->assertArrayNotHasKey( 'item_category3', $item );
	}
}
