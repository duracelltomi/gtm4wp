<?php
/**
 * Unit tests for the PageVariables module.
 *
 * @package GTM4WP
 */

namespace GTM4WP\Tests\unit\Modules;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use GTM4WP\Modules\PageVariables\PageVariablesModule;
use GTM4WP\Modules\VisitorData\VisitorDataModule;
use GTM4WP\Modules\VisitorData\VisitorField;
use GTM4WP\Options\Options;
use GTM4WP\Tests\unit\TestCase;

/**
 * Covers key branches of the data layer population ported from
 * gtm4wp_add_basic_datalayer_data(), including the search term XSS
 * regression test absorbed from the 1.x test suite.
 */
final class PageVariablesModuleTest extends TestCase {

	/**
	 * Snapshot of $_SERVER, restored in tearDown so header-reading tests do
	 * not leak state into siblings even if an assertion fails early (TS-7).
	 *
	 * @var array<string, mixed>
	 */
	private array $server_backup = array();

	/**
	 * A real serialized post meta value, as get_post_meta( $id ) hands it over:
	 * the array an SEO plugin stored, still packed, because the no-key branch of
	 * get_metadata_raw() is the one that never unserializes.
	 *
	 * @var string
	 */
	private const SERIALIZED_META_VALUE = 'a:2:{s:5:"@type";s:19:"SoftwareApplication";s:4:"name";s:11:"%seo_title%";}';

	protected function setUp(): void {
		parent::setUp();

		$this->server_backup = $_SERVER;

		Functions\stubEscapeFunctions();

		// #400: posts are not password-protected unless a test says so (TS-16).
		Functions\when( 'post_password_required' )->justReturn( false );

		// TS-16 / UC-3: stubbed in this file's own setUp, and no more permissive
		// than the real function - wp_specialchars_decode() with ENT_QUOTES
		// reverses exactly the five entities _wp_specialchars() writes.
		Functions\when( 'wp_specialchars_decode' )->alias(
			static fn ( $value, $quote_style = ENT_NOQUOTES ) => str_replace(
				array( '&lt;', '&gt;', '&quot;', '&#039;', '&amp;' ),
				array( '<', '>', '"', "'", '&' ),
				(string) $value
			)
		);

		// Faithful port of the core predicate rather than a justReturn() double:
		// a stand-in that answered "never serialized" would make the suite green
		// BECAUSE the skip is untested (UC-3). Stubbed here in setUp, not in a
		// single test, so no test depends on another having defined it (TS-16).
		Functions\when( 'is_serialized' )->alias(
			static function ( $data ): bool {
				if ( ! is_string( $data ) ) {
					return false;
				}
				$data = trim( $data );
				if ( 'N;' === $data ) {
					return true;
				}
				if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
					return false;
				}
				$lastc = substr( $data, -1 );
				if ( ';' !== $lastc && '}' !== $lastc ) {
					return false;
				}
				$token = $data[0];
				switch ( $token ) {
					case 's':
						if ( '"' !== substr( $data, -2, 1 ) ) {
							return false;
						}
						// Falls through, as in core.
					case 'a':
					case 'O':
					case 'E':
						return 1 === preg_match( "/^{$token}:[0-9]+:/s", $data );
					case 'b':
					case 'i':
					case 'd':
						return 1 === preg_match( "/^{$token}:[0-9.E+-]+;\$/", $data );
				}
				return false;
			}
		);

		// Core's default rule (underscore prefix). Individual tests override it
		// to exercise the plugin-declared-protected branch the filter enables.
		Functions\when( 'is_protected_meta' )->alias(
			static fn ( $meta_key ): bool => str_starts_with( (string) $meta_key, '_' )
		);

		// All conditional tags default to false; individual tests override.
		foreach ( array(
			'is_singular',
			'is_archive',
			'is_post_type_archive',
			'is_search',
			'is_front_page',
			'is_home',
			'is_404',
			'is_category',
			'is_tag',
			'is_tax',
			'is_author',
			'is_year',
			'is_month',
			'is_day',
			'is_time',
			'is_date',
			'is_user_logged_in',
		) as $conditional ) {
			Functions\when( $conditional )->justReturn( false );
		}

		$GLOBALS['wp_query'] = (object) array(
			'post_count'  => 0,
			'found_posts' => 0,
		);

		// The module resolves the singular post once via get_post(); mirror
		// WordPress by returning the global post, or null when it is not set up.
		Functions\when( 'get_post' )->alias( static fn () => $GLOBALS['post'] ?? null );

		// PublishPress Authors absent by default (TS-16). Brain Monkey defines a
		// mocked function process-wide and permanently, so once ANY test stubs
		// get_multiple_authors() every later test sees function_exists() === true
		// and errors unless it sets its own expectation. Declaring it here as "no
		// PublishPress authors" is outcome-equivalent to the function being
		// absent - the module collects an empty $multiple_authors either way and
		// takes the get_userdata() fallback - and it makes every test in this
		// class independent of execution order. The four PublishPress tests
		// override it with their own Functions\when().
		Functions\when( 'get_multiple_authors' )->justReturn( array() );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_query'], $GLOBALS['post'] );
		$_SERVER = $this->server_backup;
		parent::tearDown();
	}

	/**
	 * Builds a booted module with the given stored options.
	 *
	 * @param array<string, mixed> $stored Stored option values.
	 * @return PageVariablesModule
	 */
	private function make_module( array $stored = array() ): PageVariablesModule {
		Functions\when( 'get_option' )->justReturn( $stored );

		$module  = new PageVariablesModule();
		$options = new Options( $module->defaults() );
		$module->frontend( $options );

		return $module;
	}

	public function test_search_page_data_with_raw_search_term(): void {
		Functions\when( 'is_search' )->justReturn( true );

		// #274: the RAW query is read (get_search_query( false )) so the classic
		// and the cache-safe tier report one string; the hex-flag JSON sink is
		// what neutralises it (ContainerCodeTest::
		// test_header_begin_hex_encodes_raw_breakout_characters_in_datalayer_values).
		$malicious_term = '<script>alert("xss")</script>';
		Functions\when( 'get_search_query' )->alias(
			static function ( $escaped = true ) use ( $malicious_term ) {
				return $escaped ? htmlspecialchars( $malicious_term, ENT_QUOTES, 'UTF-8' ) : $malicious_term;
			}
		);

		$_SERVER['HTTP_REFERER'] = 'https://example.com/page/?param=value';
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		$GLOBALS['wp_query']->post_count = 5;

		$module     = $this->make_module( array( GTM4WP_OPTION_INCLUDE_SEARCHDATA => true ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'search-results', $data_layer['pagePostType'] );
		$this->assertSame( 5, $data_layer['siteSearchResults'] );

		// Raw in the ARRAY: the value must not arrive pre-encoded (RI-4), the
		// script sink encodes it once.
		$this->assertSame( $malicious_term, $data_layer['siteSearchTerm'] );

		// Referrer query strings are rawurlencoded as in 1.x.
		$this->assertSame( 'https://example.com/page/?param%3Dvalue', $data_layer['siteSearchFrom'] );

		unset( $_SERVER['HTTP_REFERER'] );
	}

	public function test_site_id_typed_as_number(): void {
		// WP_Site (get_blog_details) exposes blog_id as a numeric STRING. The
		// data layer encode no longer numeric-coerces (JSON_NUMERIC_CHECK
		// removed - it mangled leading-zero SKUs/order numbers), so the module
		// must type siteID itself for it to keep reaching GTM as a JSON number.
		// The fixture feeds the WP-realistic string form on purpose (TS-13).
		Functions\when( 'get_blog_details' )->justReturn(
			(object) array(
				'blog_id'  => '3',
				'blogname' => 'Site three',
			)
		);

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_SITEID   => true,
				GTM4WP_OPTION_INCLUDE_SITENAME => true,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 3, $data_layer['siteID'], 'siteID must be typed as an int.' );
		$this->assertSame( 'Site three', $data_layer['siteName'] );
	}

	/**
	 * #276 (RI-13): on a single site get_blog_details() does not exist; the
	 * variables carry the site's own id and name, never 0 / '' placeholders,
	 * and only the variable whose option is on. Separate process: another
	 * test stubs get_blog_details() for the rest of the run (TS-16).
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_single_site_reports_its_own_id_and_name_and_only_the_enabled_variable(): void {
		$this->assertFalse( function_exists( 'get_blog_details' ), 'Precondition: single site.' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'My single site' );

		$data_layer = $this->make_module( array( GTM4WP_OPTION_INCLUDE_SITENAME => true ) )
			->add_datalayer_data( array() );

		$this->assertSame( 'My single site', $data_layer['siteName'] );
		$this->assertArrayNotHasKey( 'siteID', $data_layer, 'Only the enabled variable is emitted.' );

		$data_layer = $this->make_module( array( GTM4WP_OPTION_INCLUDE_SITEID => true ) )
			->add_datalayer_data( array() );

		$this->assertSame( 1, $data_layer['siteID'] );
		$this->assertArrayNotHasKey( 'siteName', $data_layer );
	}

	/**
	 * #277 (RI-13): the identity variables are omitted for a logged-out visitor
	 * on the classic data layer too, as the cache-safe tier already did;
	 * visitorType keeps its documented logged-out value.
	 */
	public function test_identity_variables_are_omitted_for_a_logged_out_visitor(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'              => 0,
				'roles'           => array(),
				'user_email'      => '',
				'user_registered' => '',
				'user_login'      => '',
			)
		);

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_USERROLE    => true,
				GTM4WP_OPTION_INCLUDE_USEREMAIL   => true,
				GTM4WP_OPTION_INCLUDE_USERREGDATE => true,
				GTM4WP_OPTION_INCLUDE_USERNAME    => true,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 'visitor-logged-out', $data_layer['visitorType'] );
		foreach ( array( 'visitorEmail', 'visitorEmailHash', 'visitorRegistrationDate', 'visitorUsername' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $data_layer, "{$key} must be omitted, not emitted empty." );
		}
	}

	/**
	 * #277: an empty value and the '0000-00-00' registration rows imports leave
	 * behind are omitted (strtotime() would turn the latter into a year-0
	 * timestamp), on both tiers.
	 */
	public function test_empty_identity_values_are_omitted_on_both_tiers(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'              => 7,
				'roles'           => array( 'subscriber' ),
				'user_email'      => '',
				'user_registered' => '0000-00-00 00:00:00',
				'user_login'      => 'seven',
			)
		);

		$module     = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_USEREMAIL   => true,
				GTM4WP_OPTION_INCLUDE_USERREGDATE => true,
				GTM4WP_OPTION_INCLUDE_USERNAME    => true,
			)
		);
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'visitorEmail', $data_layer );
		$this->assertArrayNotHasKey( 'visitorEmailHash', $data_layer );
		$this->assertArrayNotHasKey( 'visitorRegistrationDate', $data_layer );
		$this->assertSame( 'seven', $data_layer['visitorUsername'] );

		$this->assertNull( $module->resolve_visitor_email() );
		$this->assertNull( $module->resolve_visitor_email_hash() );
		$this->assertNull( $module->resolve_visitor_registration_date() );
		$this->assertSame( 'seven', $module->resolve_visitor_username() );
	}

	/**
	 * #277: visitorEmailHash is normalized like the e-commerce user_data hashes
	 * (lower-cased, gmail dots and plus tags folded) on both tiers.
	 */
	public function test_visitor_email_hash_is_normalized_like_user_data(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'              => 7,
				'roles'           => array( 'subscriber' ),
				'user_email'      => 'Jane.Doe+shopping@Gmail.com',
				'user_registered' => '2020-01-01 00:00:00',
				'user_login'      => 'jane',
			)
		);

		$module     = $this->make_module( array( GTM4WP_OPTION_INCLUDE_USEREMAIL => true ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Jane.Doe+shopping@Gmail.com', $data_layer['visitorEmail'], 'The address itself is passed as stored.' );
		$this->assertSame( hash( 'sha256', 'janedoe@gmail.com' ), $data_layer['visitorEmailHash'] );
		$this->assertSame( hash( 'sha256', 'janedoe@gmail.com' ), $module->resolve_visitor_email_hash() );
		$this->assertSame( 1577836800, $module->resolve_visitor_registration_date() );
	}

	/**
	 * #273 (RI-4 residue): wp_title() arrives texturized and entity-encoded;
	 * pageTitle carries the text the visitor reads and the JSON sink escapes
	 * it once.
	 */
	public function test_page_title_decodes_the_entities_the_title_filters_add(): void {
		Functions\when( 'wp_title' )->justReturn( 'Marks &#038; Spencer &#8211; Tom&#8217;s &lt;b&gt;shop&lt;/b&gt;' );
		Functions\when( 'wp_strip_all_tags' )->returnArg();

		$data_layer = $this->make_module( array( GTM4WP_OPTION_INCLUDE_POSTTITLE => true ) )
			->add_datalayer_data( array() );

		$this->assertSame( "Marks & Spencer \u{2013} Tom\u{2019}s <b>shop</b>", $data_layer['pageTitle'] );
	}

	/**
	 * #272 (RI-18): with trusted proxies configured the Cloudflare country header
	 * counts only for a request that came through one of them, like visitorIP;
	 * an empty list keeps the 1.x read. Both tiers share the rule.
	 */
	public function test_cloudflare_country_is_read_only_through_a_trusted_proxy_when_proxies_are_configured(): void {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'HU';
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		try {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
			$module                 = $this->make_module(
				array(
					GTM4WP_OPTION_INCLUDE_MISCGEOCF => true,
					GTM4WP_OPTION_INCLUDE_VISITOR_IP_PROXIES => '103.21.244.0/22',
				)
			);
			$this->assertArrayNotHasKey( 'geoCloudflareCountryCode', $module->add_datalayer_data( array() ), 'Not through Cloudflare: the header is the visitor\'s claim.' );
			$this->assertNull( $module->resolve_cloudflare_country() );

			$_SERVER['REMOTE_ADDR'] = '103.21.244.7';
			$this->assertSame( 'HU', $module->add_datalayer_data( array() )['geoCloudflareCountryCode'] );
			$this->assertSame( 'HU', $module->resolve_cloudflare_country() );

			$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
			$module                 = $this->make_module( array( GTM4WP_OPTION_INCLUDE_MISCGEOCF => true ) );
			$this->assertSame( 'HU', $module->add_datalayer_data( array() )['geoCloudflareCountryCode'], 'No list configured: read as sent, as before (#75).' );
		} finally {
			unset( $_SERVER['HTTP_CF_IPCOUNTRY'], $_SERVER['REMOTE_ADDR'] );
		}
	}

	/**
	 * T117: the archive pagePostType2 chain and the date parts, unchanged by the
	 * #294 split (1.x values).
	 *
	 * @return array<string, array{0: string, 1: string, 2: array<string, string>}>
	 */
	public static function archive_type_provider(): array {
		$full_date = array(
			'pagePostDate'      => 'September 28, 2026',
			'pagePostDateYear'  => '2026',
			'pagePostDateMonth' => '09',
			'pagePostDateDay'   => '28',
		);

		return array(
			'category' => array( 'is_category', 'category-post', array() ),
			'tag'      => array( 'is_tag', 'tag-post', array() ),
			'tax'      => array( 'is_tax', 'tax-post', array() ),
			'author'   => array( 'is_author', 'author-post', array() ),
			'year'     => array( 'is_year', 'year-post', array( 'pagePostDateYear' => '2026' ) ),
			'month'    => array(
				'is_month',
				'month-post',
				array(
					'pagePostDateYear'  => '2026',
					'pagePostDateMonth' => '09',
				),
			),
			'day'      => array( 'is_day', 'day-post', $full_date ),
			'time'     => array( 'is_time', 'time-post', array() ),
			'date'     => array( 'is_date', 'date-post', $full_date ),
		);
	}

	/**
	 * One archive type per case, with the post type and date options on.
	 *
	 * @param string                $tag        The conditional tag that is true.
	 * @param string                $post_type2 Expected pagePostType2.
	 * @param array<string, string> $date_keys  Expected date variables, exactly.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'archive_type_provider' )]
	public function test_archive_page_types_and_date_parts( string $tag, string $post_type2, array $date_keys ): void {
		Functions\when( 'is_archive' )->justReturn( true );
		Functions\when( $tag )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_the_date' )->alias(
			static fn ( $format = '' ) => array(
				''  => 'September 28, 2026',
				'Y' => '2026',
				'm' => '09',
				'd' => '28',
			)[ $format ]
		);

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => true,
				GTM4WP_OPTION_INCLUDE_POSTDATE   => true,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => false,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => false,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 'post', $data_layer['pagePostType'] );
		$this->assertSame( $post_type2, $data_layer['pagePostType2'] );
		$this->assertSame(
			$date_keys,
			array_intersect_key( $data_layer, array_flip( array( 'pagePostDate', 'pagePostDateYear', 'pagePostDateMonth', 'pagePostDateDay' ) ) )
		);
	}

	public function test_date_archive_parts_are_omitted_with_the_date_option_off(): void {
		Functions\when( 'is_archive' )->justReturn( true );
		Functions\when( 'is_day' )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( 'post' );

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE => true,
				GTM4WP_OPTION_INCLUDE_POSTDATE => false,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 'day-post', $data_layer['pagePostType2'] );
		$this->assertArrayNotHasKey( 'pagePostDate', $data_layer );
		$this->assertArrayNotHasKey( 'pagePostDateYear', $data_layer );
	}

	/**
	 * T117: the query-level pagePostType values and their precedence - search,
	 * then the front page / blog home, then 404 overwrite one another.
	 */
	public function test_front_page_blog_home_and_404_page_types_and_their_precedence(): void {
		$posttype_on = array( GTM4WP_OPTION_INCLUDE_POSTTYPE => true );

		Functions\when( 'is_front_page' )->justReturn( true );
		Functions\when( 'is_home' )->justReturn( true );
		$this->assertSame( 'frontpage', $this->make_module( $posttype_on )->add_datalayer_data( array() )['pagePostType'] );
		$this->assertArrayNotHasKey(
			'pagePostType',
			$this->make_module( array( GTM4WP_OPTION_INCLUDE_POSTTYPE => false ) )->add_datalayer_data( array() )
		);

		Functions\when( 'is_front_page' )->justReturn( false );
		$this->assertSame( 'bloghome', $this->make_module( $posttype_on )->add_datalayer_data( array() )['pagePostType'] );

		Functions\when( 'is_home' )->justReturn( false );
		Functions\when( 'is_front_page' )->justReturn( true );
		Functions\when( 'is_search' )->justReturn( true );
		$this->assertSame( 'frontpage', $this->make_module( $posttype_on )->add_datalayer_data( array() )['pagePostType'], 'The front page overwrites search-results.' );

		Functions\when( 'is_404' )->justReturn( true );
		$this->assertSame( '404-error', $this->make_module( $posttype_on )->add_datalayer_data( array() )['pagePostType'], '404 overwrites everything before it.' );
	}

	public function test_search_page_type_is_set_with_the_search_data_option_off(): void {
		Functions\when( 'is_search' )->justReturn( true );

		$data_layer = $this->make_module( array( GTM4WP_OPTION_INCLUDE_SEARCHDATA => false ) )->add_datalayer_data( array() );

		$this->assertSame( 'search-results', $data_layer['pagePostType'] );
		$this->assertArrayNotHasKey( 'siteSearchTerm', $data_layer );
		$this->assertArrayNotHasKey( 'siteSearchResults', $data_layer );
	}

	/**
	 * T117 / T123e: the classic tier's logged-out values - the login state is
	 * reported, the user id of a visitor who has none is omitted.
	 */
	public function test_classic_tier_reports_logged_out_and_omits_a_zero_user_id(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_LOGGEDIN => true,
				GTM4WP_OPTION_INCLUDE_USERID   => true,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 'logged-out', $data_layer['visitorLoginState'] );
		$this->assertArrayNotHasKey( 'visitorId', $data_layer );
	}

	/**
	 * T123g: is_user_logged_in() is pluggable and can disagree with the user
	 * object; a user with no id is refused even when its other fields are filled.
	 */
	public function test_user_resolvers_refuse_a_user_without_an_id_whatever_its_fields(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'              => 0,
				'roles'           => array(),
				'user_email'      => 'ghost@example.com',
				'user_registered' => '2020-01-01 00:00:00',
				'user_login'      => 'ghost',
			)
		);

		$module = $this->make_module();

		$this->assertNull( $module->resolve_visitor_email() );
		$this->assertNull( $module->resolve_visitor_registration_date() );
		$this->assertNull( $module->resolve_visitor_username() );
	}

	/**
	 * T123h: tags are stripped BEFORE the entities are decoded, so markup the
	 * title filters encoded stays text and real tags are removed.
	 */
	public function test_page_title_strips_tags_before_decoding_entities(): void {
		Functions\when( 'wp_title' )->justReturn( 'A <em>B</em> &lt;b&gt;' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( $text ) => strip_tags( (string) $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- models the core function.

		$data_layer = $this->make_module( array( GTM4WP_OPTION_INCLUDE_POSTTITLE => true ) )
			->add_datalayer_data( array() );

		$this->assertSame( 'A B <b>', $data_layer['pageTitle'] );
	}

	/**
	 * T121: the immediate peer is normally the operator's own proxy on a private
	 * address, so the trusted-proxy check must accept private ranges.
	 */
	public function test_cloudflare_country_is_read_behind_a_private_trusted_proxy(): void {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'HU';
		$_SERVER['REMOTE_ADDR']       = '10.0.0.5';
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_MISCGEOCF          => true,
				GTM4WP_OPTION_INCLUDE_VISITOR_IP_PROXIES => '10.0.0.0/8',
			)
		);

		$this->assertSame( 'HU', $module->add_datalayer_data( array() )['geoCloudflareCountryCode'] );
		$this->assertSame( 'HU', $module->resolve_cloudflare_country() );
	}

	/**
	 * #647: under cache-safe an anonymous visitor still gets the logged-out
	 * pair the classic tier reports - a constant for every anonymous visitor,
	 * printed only on an anonymous render, each only with its own option. A
	 * logged-in render, or one whose two login signals disagree, gets nothing.
	 */
	public function test_cache_safe_anonymous_render_carries_the_logged_out_pair(): void {
		$options = array(
			GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true,
			GTM4WP_OPTION_INCLUDE_LOGGEDIN     => true,
			GTM4WP_OPTION_INCLUDE_USERROLE     => true,
			GTM4WP_OPTION_INCLUDE_USEREMAIL    => true,
		);
		$keys    = array( 'visitorLoginState', 'visitorType', 'visitorEmail', 'visitorEmailHash' );
		$visitor = static fn ( array $data_layer ) => array_intersect_key( $data_layer, array_flip( $keys ) );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'ID' => 0, 'roles' => array() ) ); // phpcs:ignore
		$this->assertSame(
			array(
				'visitorLoginState' => 'logged-out',
				'visitorType'       => 'visitor-logged-out',
			),
			$visitor( $this->make_module( $options )->add_datalayer_data( array() ) )
		);
		$this->assertSame(
			array( 'visitorLoginState' => 'logged-out' ),
			$visitor( $this->make_module( array( GTM4WP_OPTION_INCLUDE_USERROLE => false ) + $options )->add_datalayer_data( array() ) )
		);

		// The two signals disagree (a pluggable is_user_logged_in()): nothing.
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'ID' => 3, 'roles' => array( 'editor' ) ) ); // phpcs:ignore
		$this->assertSame( array(), $visitor( $this->make_module( $options )->add_datalayer_data( array() ) ) );

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->assertSame( array(), $visitor( $this->make_module( $options )->add_datalayer_data( array() ) ) );
	}

	/**
	 * #650 (decision: kept, documented in the field description): search
	 * results and 404 pages report their page type even with the option off,
	 * the only 404 signal in the data layer since 1.15.
	 */
	public function test_search_and_404_report_their_page_type_with_the_posttype_option_off(): void {
		Functions\when( 'get_search_query' )->justReturn( '' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		$module = $this->make_module( array( GTM4WP_OPTION_INCLUDE_POSTTYPE => false ) );

		Functions\when( 'is_search' )->justReturn( true );
		$this->assertSame( 'search-results', $module->add_datalayer_data( array() )['pagePostType'] ?? null );

		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'is_404' )->justReturn( true );
		$this->assertSame( '404-error', $module->add_datalayer_data( array() )['pagePostType'] ?? null );
	}

	/**
	 * #649 (decision: kept, 1.x behaviour, both tiers agree): a logged-in user
	 * with no role on this site reports an empty visitorType on both tiers.
	 */
	public function test_a_logged_in_user_with_no_role_reports_an_empty_visitor_type_on_both_tiers(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'    => 5,
				'roles' => array(),
			)
		);

		$classic = $this->make_module( array( GTM4WP_OPTION_INCLUDE_USERROLE => true ) )->add_datalayer_data( array() );
		$this->assertSame( '', $classic['visitorType'] ?? null );

		$cache_safe = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_USERROLE     => true,
				GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true,
			)
		);
		$this->assertSame( '', $cache_safe->resolve_visitor_type() );
	}

	/**
	 * #655: a stored primary id that is no longer one of the post's categories
	 * (deleted, or unassigned) is skipped, as Yoast's own reader does, and the
	 * next source is used instead of omitting both keys.
	 */
	public function test_a_primary_category_id_the_post_no_longer_has_falls_through(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_meta' )->alias(
			static fn ( $id, $key ) => array(
				'_yoast_wpseo_primary_category' => '99',
				'rank_math_primary_category'    => '7',
			)[ $key ] ?? ''
		);
		Functions\when( 'has_term' )->alias( static fn ( $term ) => 3 === (int) $term );
		Functions\when( 'get_the_category' )->justReturn( array( (object) array( 'term_id' => 3 ) ) );
		Functions\when( 'get_term' )->alias(
			static fn ( $term_id ) => 3 === (int) $term_id ? new \WP_Term( array( 'term_id' => 3, 'slug' => 'first', 'name' => 'First' ) ) : null // phpcs:ignore
		);

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE        => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES      => false,
				GTM4WP_OPTION_INCLUDE_TAGS            => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR          => false,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 'first', $data_layer['pagePrimaryCategory'] ?? null );
	}

	/**
	 * T123f: Rank Math's primary category is used when Yoast has none.
	 */
	public function test_primary_category_from_rank_math_meta(): void {
		Functions\when( 'has_term' )->justReturn( true ); // The stored primary term is still assigned (#655).
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_meta' )->alias(
			static fn ( $id, $key ) => 'rank_math_primary_category' === $key ? '9' : ''
		);
		Functions\when( 'get_the_category' )->justReturn( array( (object) array( 'term_id' => 3 ) ) );
		Functions\when( 'get_term' )->alias(
			static fn ( $term_id ) => new \WP_Term(
				array(
					'term_id' => (int) $term_id,
					'slug'    => 9 === (int) $term_id ? 'guides' : 'first',
					'name'    => 9 === (int) $term_id ? 'Guides' : 'First',
				)
			)
		);

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE        => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES      => false,
				GTM4WP_OPTION_INCLUDE_TAGS            => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR          => false,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 'guides', $data_layer['pagePrimaryCategory'], 'Rank Math wins over the first category.' );
	}

	/**
	 * T123f: a words-per-minute filter below 1 falls back to 200, never a
	 * division by zero or a negative reading time.
	 */
	public function test_reading_time_falls_back_to_200_wpm_on_a_filtered_rate_below_one(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'strip_shortcodes' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_post_field' )->justReturn( implode( ' ', array_fill( 0, 450, 'word' ) ) );
		Filters\expectApplied( 'gtm4wp_reading_time_wpm' )->andReturn( 0 );

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE    => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES  => false,
				GTM4WP_OPTION_INCLUDE_TAGS        => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR      => false,
				GTM4WP_OPTION_INCLUDE_READINGTIME => true,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 3, $data_layer['pageReadingTime'], '450 words at the 200 wpm fallback.' );
	}

	public function test_singular_post_data(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_the_category' )->justReturn(
			array(
				(object) array( 'slug' => 'news' ),
				(object) array( 'slug' => 'tech' ),
			)
		);
		Functions\when( 'get_the_tags' )->justReturn(
			array( (object) array( 'slug' => 'gtm' ) )
		);
		Functions\when( 'get_userdata' )->justReturn(
			(object) array(
				'ID'           => 7,
				'display_name' => 'Author Name',
			)
		);
		Functions\when( 'get_the_ID' )->justReturn( 42 );

		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTID   => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'post', $data_layer['pagePostType'] );
		$this->assertSame( 'single-post', $data_layer['pagePostType2'] );
		$this->assertSame( array( 'news', 'tech' ), $data_layer['pageCategory'] );
		$this->assertSame( array( 'gtm' ), $data_layer['pageAttributes'] );
		$this->assertSame( 7, $data_layer['pagePostAuthorID'] );
		$this->assertSame( 'Author Name', $data_layer['pagePostAuthor'] );
		$this->assertSame( 42, $data_layer['postID'] );
	}

	/**
	 * Regression reported on the wordpress.org support forum (shipped in 1.22.x): is_singular()
	 * being true does not guarantee the global post object is set up — unusual
	 * template routing or a plugin resetting the global can leave it null, and
	 * the module then raised "Attempt to read property ... on null" warnings on
	 * every affected page view. The post-sourced variables must be OMITTED (not
	 * emitted as '', 0 or null — a GTM trigger may test for key presence) and no
	 * PHP warning may be raised; the error handler promotes any warning to a
	 * test failure, so this test fails against the pre-fix code.
	 */
	public function test_singular_request_without_global_post_omits_post_variables_without_warning(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_the_category' )->justReturn( array() );
		Functions\when( 'get_the_tags' )->justReturn( false );
		Functions\when( 'get_object_taxonomies' )->justReturn( array( 'category' ) );
		// Must never be reached: without a post there is no post_author to look up.
		Functions\when( 'get_userdata' )->justReturn( false );

		// The reported production state: a singular request with a null post global.
		$GLOBALS['post'] = null;

		// Every singular option is ON so this test pins the omission contract for
		// EVERY post-derived block: with the post global unavailable no block may
		// emit a placeholder ('single-', false, 'closed', 'default', 0), and none
		// of the WP accessors behind the gates may run at all (most are not even
		// stubbed here - reaching one would fatal the test).
		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => true,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => true,
				GTM4WP_OPTION_INCLUDE_TAGS             => true,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID         => true,
				GTM4WP_OPTION_INCLUDE_POSTDATE         => true,
				GTM4WP_OPTION_INCLUDE_MODIFIEDDATE     => true,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST     => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA         => true,
				GTM4WP_OPTION_INCLUDE_CONTENTWORDCOUNT => true,
				GTM4WP_OPTION_INCLUDE_READINGTIME      => true,
				GTM4WP_OPTION_INCLUDE_CONTENTAGE       => true,
				GTM4WP_OPTION_INCLUDE_COMMENTCOUNT     => true,
				GTM4WP_OPTION_INCLUDE_PAGETEMPLATE     => true,
				GTM4WP_OPTION_INCLUDE_FEATUREDIMAGE    => true,
				GTM4WP_OPTION_INCLUDE_PAGEHIERARCHY    => true,
				GTM4WP_OPTION_INCLUDE_POSTSTICKY       => true,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY  => true,
				GTM4WP_OPTION_INCLUDE_POSTID           => true,
				GTM4WP_OPTION_INCLUDE_POSTFORMAT       => true,
			)
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test-only: promotes the reported PHP warning to a test failure; restored in finally.
		set_error_handler(
			static function ( int $errno, string $errstr ): bool {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only exception; the message is reported by PHPUnit, never rendered as HTML.
				throw new \ErrorException( $errstr, 0, $errno );
			},
			E_WARNING | E_NOTICE
		);

		try {
			$data_layer = $module->add_datalayer_data( array() );
		} finally {
			restore_error_handler();
		}

		$post_sourced_keys = array(
			'pagePostType',
			'pagePostType2',
			'pageCategory',
			'pageAttributes',
			'pagePostAuthor',
			'pagePostAuthorID',
			'pagePostDate',
			'pagePostDateUnix',
			'pageModifiedDate',
			'pageModifiedDateUnix',
			'pagePostTerms',
			'pageContentWordCount',
			'pageReadingTime',
			'pageContentAgeDays',
			'pageCommentCount',
			'pageCommentStatus',
			'pageTemplate',
			'pageHasFeaturedImage',
			'pageParentID',
			'pageDepth',
			'pagePostSticky',
			'pagePrimaryCategory',
			'pagePrimaryCategoryName',
			'postID',
			'postFormat',
		);
		foreach ( $post_sourced_keys as $post_sourced_key ) {
			$this->assertArrayNotHasKey( $post_sourced_key, $data_layer, "'{$post_sourced_key}' must be omitted, not emitted with a placeholder value, when the global post is unavailable." );
		}
	}

	/**
	 * #315: the search block reads the same global. Core's is_search() only
	 * guarantees the global is SET, not that the object carries post_count (a
	 * plugin may swap in its own), so the result count is gated like the post
	 * counts: omitted, no warning.
	 */
	public function test_search_result_count_omitted_without_warning_when_the_main_query_global_is_unavailable(): void {
		Functions\when( 'is_search' )->justReturn( true );
		Functions\when( 'get_search_query' )->justReturn( 'term' );
		// The referer leg is reached whenever another test's $_SERVER leaks in
		// (TS-7/TS-16): own stubs, own empty referer.
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		unset( $_SERVER['HTTP_REFERER'] );
		$GLOBALS['wp_query'] = null;

		$module = $this->make_module( array( GTM4WP_OPTION_INCLUDE_SEARCHDATA => true ) );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test-only: promotes the PHP warning to a test failure; restored in finally.
		set_error_handler(
			static function ( int $errno, string $errstr ): bool {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only exception; the message is reported by PHPUnit, never rendered as HTML.
				throw new \ErrorException( $errstr, 0, $errno );
			},
			E_WARNING | E_NOTICE
		);

		try {
			$data_layer = $module->add_datalayer_data( array() );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( 'search-results', $data_layer['pagePostType'] );
		$this->assertSame( 'term', $data_layer['siteSearchTerm'] );
		$this->assertArrayNotHasKey( 'siteSearchResults', $data_layer, 'The result count must be omitted, not 0, when the main query global is unavailable.' );
	}

	/**
	 * The RI-13 sibling of the null-post case: the main query global is not
	 * guaranteed either (a plugin resetting it, the compile fired before the
	 * main query exists). The two count variables must be omitted - never
	 * emitted as 0 placeholders - and no PHP warning may be raised; with the
	 * global back, they emit as ints (also when a filter hands back strings).
	 */
	public function test_post_count_omitted_without_warning_when_the_main_query_global_is_unavailable(): void {
		$GLOBALS['wp_query'] = null;

		$module = $this->make_module( array( GTM4WP_OPTION_INCLUDE_POSTCOUNT => true ) );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test-only: promotes the PHP warning to a test failure; restored in finally.
		set_error_handler(
			static function ( int $errno, string $errstr ): bool {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only exception; the message is reported by PHPUnit, never rendered as HTML.
				throw new \ErrorException( $errstr, 0, $errno );
			},
			E_WARNING | E_NOTICE
		);

		try {
			$data_layer = $module->add_datalayer_data( array() );
		} finally {
			restore_error_handler();
		}

		$this->assertArrayNotHasKey( 'postCountOnPage', $data_layer, 'The on-page count must be omitted, not 0, when the main query global is unavailable.' );
		$this->assertArrayNotHasKey( 'postCountTotal', $data_layer, 'The total count must be omitted, not 0, when the main query global is unavailable.' );

		// With the main query available the counts emit as ints as before - the
		// found_posts fixture is a numeric string on purpose (TS-13; the data
		// layer encode no longer numeric-coerces).
		$GLOBALS['wp_query'] = (object) array(
			'post_count'  => 7,
			'found_posts' => '40',
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 7, $data_layer['postCountOnPage'] );
		$this->assertSame( 40, $data_layer['postCountTotal'] );
	}

	/**
	 * The postFormat variable must name the actual format. The short-ternary variant
	 * inherited from 1.x emitted '' for every post that HAD a format and
	 * 'standard' otherwise, so the variable could never distinguish formats.
	 */
	public function test_post_format_reports_the_actual_format_falling_back_to_standard(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => false,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => false,
				GTM4WP_OPTION_INCLUDE_POSTFORMAT => true,
			)
		);

		Functions\when( 'get_post_format' )->justReturn( 'gallery' );
		$this->assertSame( 'gallery', $module->add_datalayer_data( array() )['postFormat'], 'A post with a format must report the format slug, not "".' );

		Functions\when( 'get_post_format' )->justReturn( false );
		$this->assertSame( 'standard', $module->add_datalayer_data( array() )['postFormat'], 'A standard post (get_post_format() false) reports "standard".' );
	}

	/**
	 * The two Unix-timestamp keys are typed as ints at source (arithmetic
	 * consumers; parity with siteID) while the zero-padded date parts stay
	 * byte-exact strings - the JSON_NUMERIC_CHECK regression class. The
	 * fixtures feed the WP-realistic string forms on purpose (TS-13:
	 * get_the_date() returns strings for every format, including 'U').
	 */
	public function test_post_date_unix_typed_as_int_while_padded_parts_stay_strings(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		Functions\when( 'get_the_date' )->alias(
			static function ( $format = '' ) {
				if ( 'U' === $format ) {
					return '1753142400';
				}
				return 'm' === $format ? '07' : '2026-07-22';
			}
		);
		Functions\when( 'get_the_modified_date' )->alias(
			static function ( $format = '' ) {
				return 'U' === $format ? '1753228800' : '2026-07-23';
			}
		);

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_AUTHORID     => false,
				GTM4WP_OPTION_INCLUDE_POSTDATE     => true,
				GTM4WP_OPTION_INCLUDE_MODIFIEDDATE => true,
			)
		)->add_datalayer_data( array() );

		$this->assertSame( 1753142400, $data_layer['pagePostDateUnix'], 'pagePostDateUnix must be typed int at source.' );
		$this->assertSame( '07', $data_layer['pagePostDateMonth'], 'Zero-padded date parts must stay strings ("07" must not become 7).' );
		$this->assertSame( 1753228800, $data_layer['pageModifiedDateUnix'], 'pageModifiedDateUnix must be typed int at source.' );
		$this->assertSame( '2026-07-23', $data_layer['pageModifiedDate'] );
	}

	/**
	 * Issue #220: with the "include parent categories" option ON, each of the
	 * post's category slugs is followed by its ancestor slugs (get_ancestors()
	 * order: immediate parent first, up to the top-level category).
	 */
	public function test_parent_categories_included_on_single_post_when_enabled(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_category' )->justReturn(
			array(
				(object) array(
					'slug'    => 'child',
					'term_id' => 30,
				),
			)
		);
		// Ancestry chain: child (term 30), parent (term 20), grandparent (term 10).
		Functions\when( 'get_ancestors' )->alias(
			static fn ( int $term_id, string $taxonomy ): array =>
				( 30 === $term_id && 'category' === $taxonomy ) ? array( 20, 10 ) : array()
		);
		Functions\when( 'get_term' )->alias(
			static function ( int $term_id ) {
				$slugs = array(
					20 => 'parent',
					10 => 'grandparent',
				);
				return new \WP_Term(
					array(
						'term_id' => $term_id,
						'slug'    => $slugs[ $term_id ] ?? 'unknown',
					)
				);
			}
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_TAGS             => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => true,
				GTM4WP_OPTION_INCLUDE_PARENTCATEGORIES => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'child', 'parent', 'grandparent' ), $data_layer['pageCategory'] );
	}

	/**
	 * Issue #220 negative case: with the option OFF (the default) the ancestor
	 * slugs must NOT appear - the output stays exactly the immediate category
	 * slugs, as in 1.x. get_ancestors() is stubbed to return parents anyway to
	 * prove the code path is not even consulted when the option is off.
	 */
	public function test_parent_categories_excluded_on_single_post_when_disabled(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_category' )->justReturn(
			array(
				(object) array(
					'slug'    => 'child',
					'term_id' => 30,
				),
			)
		);
		Functions\when( 'get_ancestors' )->justReturn( array( 20 ) );
		Functions\when( 'get_term' )->justReturn(
			new \WP_Term(
				array(
					'term_id' => 20,
					'slug'    => 'parent',
				)
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_TAGS             => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => true,
				GTM4WP_OPTION_INCLUDE_PARENTCATEGORIES => false,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'child' ), $data_layer['pageCategory'] );
		$this->assertNotContains( 'parent', $data_layer['pageCategory'] );
	}

	/**
	 * Issue #220: two categories that share the same ancestor must not repeat
	 * the shared parent slug - the list is de-duplicated while keeping order.
	 */
	public function test_parent_categories_deduped_when_categories_share_ancestor(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_category' )->justReturn(
			array(
				(object) array(
					'slug'    => 'news',
					'term_id' => 30,
				),
				(object) array(
					'slug'    => 'tech',
					'term_id' => 31,
				),
			)
		);
		// Both categories share the top-level "blog" (term 10) parent.
		Functions\when( 'get_ancestors' )->justReturn( array( 10 ) );
		Functions\when( 'get_term' )->justReturn(
			new \WP_Term(
				array(
					'term_id' => 10,
					'slug'    => 'blog',
				)
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_TAGS             => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => true,
				GTM4WP_OPTION_INCLUDE_PARENTCATEGORIES => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		// "blog" appears once even though both news and tech report it.
		$this->assertSame( array( 'news', 'blog', 'tech' ), $data_layer['pageCategory'] );
	}

	/**
	 * Issue #220: the parent-category inclusion also applies to the second
	 * pageCategory build site - the category / taxonomy archive path.
	 */
	public function test_parent_categories_included_on_category_archive_when_enabled(): void {
		Functions\when( 'is_archive' )->justReturn( true );
		Functions\when( 'is_category' )->justReturn( true );
		Functions\when( 'get_the_category' )->justReturn(
			array(
				(object) array(
					'slug'    => 'child',
					'term_id' => 30,
				),
			)
		);
		Functions\when( 'get_ancestors' )->justReturn( array( 20 ) );
		Functions\when( 'get_term' )->justReturn(
			new \WP_Term(
				array(
					'term_id' => 20,
					'slug'    => 'parent',
				)
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => true,
				GTM4WP_OPTION_INCLUDE_PARENTCATEGORIES => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'child', 'parent' ), $data_layer['pageCategory'] );
	}

	public function test_content_word_count_and_reading_time(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'strip_shortcodes' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_post_field' )->justReturn( implode( ' ', array_fill( 0, 450, 'word' ) ) );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => false,
				GTM4WP_OPTION_INCLUDE_TAGS             => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => false,
				GTM4WP_OPTION_INCLUDE_CONTENTWORDCOUNT => true,
				GTM4WP_OPTION_INCLUDE_READINGTIME      => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 450, $data_layer['pageContentWordCount'] );
		// 450 words / 200 wpm rounds up to 3 minutes.
		$this->assertSame( 3, $data_layer['pageReadingTime'] );
	}

	/**
	 * Regression: str_word_count() only recognizes ASCII letters, so it returned 0
	 * for Cyrillic/CJK content (making pageContentWordCount 0 and collapsing
	 * pageReadingTime to a constant 1 minute on every non-English site) and
	 * over-counted Latin text with diacritics, where each multi-byte character
	 * split a word.
	 *
	 * @param string $content  Post content.
	 * @param int    $expected Expected word count.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'non_ascii_content_provider' )]
	public function test_content_word_count_is_utf8_aware( string $content, int $expected ): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'strip_shortcodes' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_post_field' )->justReturn( $content );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => false,
				GTM4WP_OPTION_INCLUDE_TAGS             => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => false,
				GTM4WP_OPTION_INCLUDE_CONTENTWORDCOUNT => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( $expected, $data_layer['pageContentWordCount'] );
		// The old implementation's failure mode was a flat zero; assert it is gone
		// explicitly so a relapse cannot pass by coincidence.
		$this->assertNotSame( 0, $data_layer['pageContentWordCount'] );
	}

	/**
	 * Post content in scripts PHP's str_word_count() does not handle, with the
	 * word count a reader would give.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function non_ascii_content_provider(): array {
		return array(
			'latin ascii'           => array( 'Hello world this is a test', 6 ),
			'latin with diacritics' => array( 'Größe Straße Übung', 3 ),
			'cyrillic'              => array( 'Привет мир это тестовая статья', 5 ),
			'greek'                 => array( 'Καλημέρα κόσμε φίλε', 3 ),
			'japanese'              => array( 'これはテストの記事です', 11 ),
			'mixed latin and cjk'   => array( 'WordPress の記事', 4 ),
		);
	}

	/**
	 * Regression: pageReadingTime collapsed to 1 minute for every post on a
	 * non-Latin-script site, because the word count underlying it was always 0.
	 */
	public function test_reading_time_is_computed_from_the_utf8_word_count(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'strip_shortcodes' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_post_field' )->justReturn( implode( ' ', array_fill( 0, 450, 'слово' ) ) );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => false,
				GTM4WP_OPTION_INCLUDE_TAGS             => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => false,
				GTM4WP_OPTION_INCLUDE_CONTENTWORDCOUNT => true,
				GTM4WP_OPTION_INCLUDE_READINGTIME      => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 450, $data_layer['pageContentWordCount'] );
		$this->assertSame( 3, $data_layer['pageReadingTime'], '450 Cyrillic words / 200 wpm rounds up to 3 minutes, not the 1 the ASCII-only count produced.' );
	}

	/**
	 * The taxonomy terms and the post meta are separate opt-ins since 2.0: the
	 * combined option published every public custom field while describing only
	 * the taxonomies. Terms-only must emit no `meta` key at all.
	 */
	public function test_post_terms_option_alone_does_not_publish_post_meta(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => false,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'Fiction' ), $data_layer['pagePostTerms']['genre'] );
		$this->assertArrayNotHasKey( 'meta', $data_layer['pagePostTerms'], 'Enabling taxonomy terms must not publish custom fields.' );
		// The value itself must be nowhere in the payload, not merely off the key.
		$this->assertStringNotContainsString( 'secret-internal-note', wp_json_encode( $data_layer ) );
	}

	/**
	 * Term names arrive as they were typed, not as WordPress stored them: a
	 * genre saved as "Sci-Fi & Fantasy" is read back as "Sci-Fi &amp; Fantasy",
	 * and the e-commerce items have reported the typed form since the shared
	 * decode landed - so a GTM trigger on the name matches the same string on
	 * every variable. Both directions: the typed form present, the stored
	 * entity gone.
	 */
	public function test_post_term_names_arrive_as_typed_not_as_stored(): void {
		$this->arrange_singular_terms_and_meta();
		Functions\when( 'get_the_terms' )->justReturn(
			array(
				(object) array(
					'term_id' => 3,
					'name'    => 'Sci-Fi &amp; Fantasy',
				),
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => false,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'Sci-Fi & Fantasy' ), $data_layer['pagePostTerms']['genre'] );
		$this->assertStringNotContainsString( '&amp;', $data_layer['pagePostTerms']['genre'][0] );
	}

	/**
	 * #400: a visitor without the password gets no custom fields and no
	 * content-derived count of a password-protected post; taxonomy terms stay,
	 * as themes print them on such a post.
	 */
	public function test_password_protected_post_withholds_meta_and_content_metrics(): void {
		$this->arrange_singular_terms_and_meta();
		Functions\when( 'post_password_required' )->justReturn( true );
		Functions\when( 'strip_shortcodes' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_post_field' )->justReturn( 'one two three' );

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE         => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES       => false,
				GTM4WP_OPTION_INCLUDE_TAGS             => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR           => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST     => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA         => true,
				GTM4WP_OPTION_INCLUDE_CONTENTWORDCOUNT => true,
				GTM4WP_OPTION_INCLUDE_READINGTIME      => true,
			)
		)->add_datalayer_data( array() );

		$this->assertArrayHasKey( 'genre', $data_layer['pagePostTerms'] );
		$this->assertArrayNotHasKey( 'meta', $data_layer['pagePostTerms'] );
		$this->assertArrayNotHasKey( 'pageContentWordCount', $data_layer );
		$this->assertArrayNotHasKey( 'pageReadingTime', $data_layer );
		$this->assertStringNotContainsString( 'secret-internal-note', (string) wp_json_encode( $data_layer ) );
	}

	/**
	 * #400 with only the meta option on: no empty pagePostTerms container either.
	 */
	public function test_password_protected_post_with_only_meta_on_omits_the_container(): void {
		$this->arrange_singular_terms_and_meta();
		Functions\when( 'post_password_required' )->justReturn( true );

		$data_layer = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		)->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'pagePostTerms', $data_layer );
	}

	/**
	 * The meta option alone still fills pagePostTerms.meta, so a site that had the
	 * combined option on keeps the exact data layer shape after the migration.
	 */
	public function test_post_meta_option_alone_publishes_meta_without_taxonomies(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
		$this->assertArrayNotHasKey( 'genre', $data_layer['pagePostTerms'] );
		// Protected (underscore-prefixed) meta stays out, as it always has.
		$this->assertArrayNotHasKey( '_hidden', $data_layer['pagePostTerms']['meta'] );
	}

	/**
	 * Both on = the pre-split payload, so an upgraded site (whose meta option the
	 * migration seeds from the legacy one) sees an unchanged data layer.
	 */
	public function test_both_post_term_options_reproduce_the_combined_payload(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'Fiction' ), $data_layer['pagePostTerms']['genre'] );
		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
	}

	/**
	 * With both off the container key itself is absent - no empty pagePostTerms.
	 */
	public function test_pagepostterms_absent_when_both_options_disabled(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => false,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'pagePostTerms', $data_layer );
	}

	/**
	 * The no-key form of get_post_meta( $id ) is the single branch of the core
	 * meta API that skips maybe_unserialize(): get_metadata_raw() returns the
	 * meta cache as soon as $meta_key is empty, and update_meta_cache() fills it
	 * with the raw DB column. Every array-valued custom field therefore reached the
	 * public data layer as an opaque serialized blob - unreadable by any GTM
	 * variable, and publishing the whole nested structure the plugin keeps
	 * behind that key. Observed in production as an SEO plugin's schema
	 * template. Fails against the pre-fix code.
	 */
	public function test_serialized_post_meta_value_is_omitted(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey(
			'schema_blob',
			$data_layer['pagePostTerms']['meta'],
			'A serialized meta value must be omitted, not published as an a:2:{...} string.'
		);

		// Both directions: the key is gone AND the packed payload is nowhere in
		// the encoded output, including the placeholders it carries.
		$encoded = wp_json_encode( $data_layer );
		$this->assertStringNotContainsString( 'a:2:{', $encoded );
		$this->assertStringNotContainsString( '%seo_title%', $encoded );

		// The ordinary values are untouched.
		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
	}

	/**
	 * A multi-value key loses only its serialized entries; the real values stay,
	 * so the skip cannot be implemented as "drop the whole key on sight".
	 */
	public function test_multi_value_meta_keeps_its_unserialized_entries(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		// The serialized entry is dropped and the ONE surviving value is then
		// collapsed to a scalar - the same shape a natively single-valued key
		// emits, so the JSON type does not depend on whether a hidden sibling
		// happened to be dropped.
		$this->assertSame(
			'plain-value',
			$data_layer['pagePostTerms']['meta']['mixed_key'],
			'The serialized entry must be dropped while the real value survives, as a scalar.'
		);
	}

	/**
	 * The filter runs BEFORE the single-value collapse, and again on whatever the
	 * collapse exposes. Both halves are pinned here because the obvious
	 * simplification - one filter call after the collapse - silently republishes
	 * packed data: a single value that is itself an array keeps its serialized
	 * entries, and a key whose every entry is packed becomes emitted instead of
	 * omitted. These shapes are not reachable through the native meta path (core
	 * returns raw string columns), so only this test stands between that
	 * simplification and a regression.
	 */
	public function test_nested_serialized_meta_values_are_dropped_at_every_depth(): void {
		$this->arrange_singular_terms_and_meta();

		Functions\when( 'get_post_meta' )->justReturn(
			array(
				// One value, itself an array mixing a real entry with a packed one.
				'nested_mixed' => array( array( 'keep-me', self::SERIALIZED_META_VALUE ) ),
				// One value, itself an array of nothing but packed entries.
				'nested_all'   => array( array( self::SERIALIZED_META_VALUE ) ),
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame(
			array( 'keep-me' ),
			$data_layer['pagePostTerms']['meta']['nested_mixed'],
			'A packed entry one level down must be dropped, not published.'
		);
		$this->assertArrayNotHasKey(
			'nested_all',
			$data_layer['pagePostTerms']['meta'],
			'A key with nothing but packed entries must be omitted, not emitted.'
		);
		// TS-2, the other direction: no packed payload anywhere in the output.
		$this->assertStringNotContainsString( 'a:2:{', wp_json_encode( $data_layer ) );
	}

	/**
	 * Nothing survives the gates, so the container itself must be OMITTED rather
	 * than emitted empty: PHP's array() encodes as a JSON [], which is truthy in
	 * JavaScript and a different type from the object the populated form
	 * produces. The allow-list makes this the routine case, not a rare one - any
	 * post that does not carry the named keys reaches it.
	 */
	public function test_meta_container_is_omitted_when_no_key_survives(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST  => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA      => true,
				// Names a key this post does not carry.
				GTM4WP_OPTION_INCLUDE_POSTMETA_KEYS => 'a_key_this_post_does_not_have',
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		// #275: with nothing surviving, the whole container is absent - never
		// `"pagePostTerms":[]`, a truthy value of the wrong type.
		$this->assertArrayNotHasKey( 'pagePostTerms', $data_layer );
		$this->assertStringNotContainsString( '"meta":[]', wp_json_encode( $data_layer ) );
	}

	/**
	 * #275 (RI-13, #197's outer sibling): the terms option on a post type with
	 * no taxonomies (a default page) must omit the container, not emit `[]`.
	 */
	public function test_pagepostterms_absent_when_the_post_type_has_no_taxonomies(): void {
		$this->arrange_singular_terms_and_meta();
		Functions\when( 'get_object_taxonomies' )->justReturn( array() );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => false,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'pagePostTerms', $data_layer );
		$this->assertStringNotContainsString( '"pagePostTerms":[]', wp_json_encode( $data_layer ) );
	}

	/**
	 * The populated form is unchanged by #275: terms and meta share the object.
	 */
	public function test_pagepostterms_keeps_terms_and_meta_together_when_both_exist(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST  => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA      => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA_KEYS => 'internal_note',
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'Fiction' ), $data_layer['pagePostTerms']['genre'] );
		$this->assertSame( array( 'internal_note' => 'secret-internal-note' ), $data_layer['pagePostTerms']['meta'] );
	}

	/**
	 * The underscore prefix is a UI convention, not a privacy boundary: Yoast
	 * writes _yoast_wpseo_* and is excluded by it, Rank Math writes rank_math_*
	 * and is not. Going through is_protected_meta() means a plugin or site that
	 * declares its own keys protected through the core filter is honoured.
	 */
	public function test_plugin_declared_protected_meta_is_excluded(): void {
		$this->arrange_singular_terms_and_meta();

		// What the core is_protected_meta filter lets a plugin do: protect a key
		// that carries no underscore prefix at all.
		Functions\when( 'is_protected_meta' )->alias(
			static fn ( $meta_key ): bool => str_starts_with( (string) $meta_key, '_' ) || 'plugin_secret' === $meta_key
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'plugin_secret', $data_layer['pagePostTerms']['meta'] );
		$this->assertStringNotContainsString( 'declared-protected', wp_json_encode( $data_layer ) );
		// The gate must not have swallowed the unprotected sibling.
		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
	}

	/**
	 * The underscore test is the FLOOR; is_protected_meta() may only ever ADD
	 * exclusions on top of it. Core returns the is_protected_meta filter's value
	 * verbatim, so a site callback can report an underscore-prefixed key as NOT
	 * protected - the ecosystem uses that filter for admin-UI visibility (making
	 * a key editable in the Custom Fields metabox), not for public-output
	 * privacy. Such a key must still never reach the public page's data layer.
	 */
	public function test_underscore_meta_stays_withheld_when_a_site_filter_unprotects_it(): void {
		$this->arrange_singular_terms_and_meta();

		// A site callback that unprotects one underscore-prefixed key while
		// leaving core's default rule in place for every other key.
		Functions\when( 'is_protected_meta' )->alias(
			static fn ( $meta_key ): bool => '_hidden' !== $meta_key && str_starts_with( (string) $meta_key, '_' )
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA     => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( '_hidden', $data_layer['pagePostTerms']['meta'] );
		// TS-2, the other direction: the key name must not survive anywhere in
		// the encoded payload either.
		$this->assertStringNotContainsString( '"_hidden"', wp_json_encode( $data_layer ) );
		// The floor must not have swallowed anything it should not: the
		// filter-added exclusion is still honoured for a non-underscore key
		// elsewhere (test_plugin_declared_protected_meta_is_excluded), and the
		// publishable siblings are untouched here.
		$this->assertSame(
			array( 'internal_note', 'mixed_key', 'plugin_secret' ),
			array_keys( $data_layer['pagePostTerms']['meta'] ),
			'Only the unprotected key may be withheld by the underscore floor.'
		);
	}

	/**
	 * The allow-list, once filled in, is the whole rule - the grant half.
	 */
	public function test_post_meta_allow_list_publishes_only_the_named_keys(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST  => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA      => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA_KEYS => 'internal_note',
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		// Grant.
		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
		// Deny: every other publishable key is gone, including the ones that were
		// published a moment ago with the list empty.
		$this->assertSame(
			array( 'internal_note' ),
			array_keys( $data_layer['pagePostTerms']['meta'] ),
			'With a list configured, nothing outside it may be published.'
		);
		$this->assertStringNotContainsString( 'plain-value', wp_json_encode( $data_layer ) );
	}

	/**
	 * #203 regression: the allow-list reader casts the stored option through
	 * Field::to_string(), so a non-scalar stored value (a corrupt import, a
	 * filter mistake) collapses to the empty-list default - every public key
	 * still publishes - instead of warning "Array to string conversion" and
	 * silently suppressing the whole feature behind an 'Array' allow-list.
	 */
	public function test_non_scalar_post_meta_allow_list_behaves_like_the_empty_default_without_warning(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST  => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA      => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA_KEYS => array( 'internal_note' ),
			)
		);

		// The throwing handler is the load-bearing half: a bare (string) cast
		// warns, and warnings are not failures by default (TC-14 recipe).
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test-only warning trap.
		set_error_handler(
			static function ( $errno, $errstr ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only.
				throw new \RuntimeException( $errstr );
			},
			E_WARNING | E_NOTICE
		);

		try {
			$data_layer = $module->add_datalayer_data( array() );
		} finally {
			restore_error_handler();
		}

		// The public keys still publish (empty-list behaviour), and no literal
		// 'Array' allow-list suppressed them.
		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
		$this->assertSame( 'plain-value', $data_layer['pagePostTerms']['meta']['mixed_key'] );
	}

	/**
	 * The allow-list is a filter on what may be considered, never a grant. The
	 * field description promises "Protected fields and the
	 * gtm4wp_post_meta_in_datalayer filter still apply on top of this list", and
	 * only the ORDER of the three guards enforces it - so a refactor that makes
	 * the list authoritative would break a promise printed in the settings screen
	 * with nothing going red. These two cases are that promise's only anchor.
	 */
	public function test_allow_listed_key_is_still_withheld_when_protected(): void {
		$this->arrange_singular_terms_and_meta();

		Functions\when( 'is_protected_meta' )->alias(
			static fn ( $meta_key ): bool => str_starts_with( (string) $meta_key, '_' ) || 'plugin_secret' === $meta_key
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST  => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA      => true,
				// The admin names the protected key explicitly. The list must not
				// override the protection.
				GTM4WP_OPTION_INCLUDE_POSTMETA_KEYS => "plugin_secret\ninternal_note",
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'plugin_secret', $data_layer['pagePostTerms']['meta'] );
		$this->assertStringNotContainsString( 'declared-protected', wp_json_encode( $data_layer ) );
		// The other named key is unaffected, so the gate withheld one key rather
		// than emptying the list.
		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
	}

	/**
	 * Sibling of the case above for the other gate the description names.
	 */
	public function test_allow_listed_key_is_still_withheld_when_the_filter_rejects_it(): void {
		$this->arrange_singular_terms_and_meta();

		Filters\expectApplied( 'gtm4wp_post_meta_in_datalayer' )
			->andReturnUsing(
				static fn ( $default_value, $meta_key ) => 'internal_note' !== $meta_key
			);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST  => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA      => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA_KEYS => "internal_note\nmixed_key",
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'internal_note', $data_layer['pagePostTerms']['meta'] );
		$this->assertStringNotContainsString( 'secret-internal-note', wp_json_encode( $data_layer ) );
		// The sibling the filter accepted is still published, so the filter
		// rejected one key rather than the whole list.
		$this->assertSame( 'plain-value', $data_layer['pagePostTerms']['meta']['mixed_key'] );
	}

	/**
	 * An empty allow-list is the default and must keep the pre-2.0 behaviour:
	 * every non-protected key is published, so the migration seeding cannot
	 * change what an upgraded site already sends.
	 */
	public function test_empty_post_meta_allow_list_publishes_every_public_key(): void {
		$this->arrange_singular_terms_and_meta();

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_POSTTERMLIST  => false,
				GTM4WP_OPTION_INCLUDE_POSTMETA      => true,
				GTM4WP_OPTION_INCLUDE_POSTMETA_KEYS => '',
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'secret-internal-note', $data_layer['pagePostTerms']['meta']['internal_note'] );
		$this->assertSame( 'declared-protected', $data_layer['pagePostTerms']['meta']['plugin_secret'] );
		$this->assertSame( 'plain-value', $data_layer['pagePostTerms']['meta']['mixed_key'] );
	}

	/**
	 * The list parser accepts the shapes the field description promises, and is
	 * the single rule the AdminSchema sanitizer normalizes with.
	 */
	public function test_meta_key_list_parser_accepts_lines_and_commas(): void {
		$this->assertSame(
			array( 'alpha', 'beta', 'gamma' ),
			PageVariablesModule::parse_meta_key_list( "alpha\n beta ,gamma\n\n" ),
			'Newlines and commas mix freely; entries are trimmed and blanks dropped.'
		);

		$this->assertSame(
			array( 'alpha' ),
			PageVariablesModule::parse_meta_key_list( "alpha\nalpha" ),
			'Duplicates collapse so the stored list is what the reader honours.'
		);

		$this->assertSame( array(), PageVariablesModule::parse_meta_key_list( "  \n , \n" ) );
	}

	/**
	 * Shared fixture for the taxonomy/meta split tests: a singular post carrying
	 * one taxonomy term, one public custom field and one protected one.
	 *
	 * @return void
	 */
	private function arrange_singular_terms_and_meta(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_object_taxonomies' )->justReturn( array( 'genre' ) );
		Functions\when( 'get_the_terms' )->justReturn( array( (object) array( 'name' => 'Fiction' ) ) );
		Functions\when( 'get_post_meta' )->justReturn(
			array(
				'internal_note' => array( 'secret-internal-note' ),
				'_hidden'       => array( 'protected' ),
				// UC-3: the real collaborator is NOT more permissive than this.
				// get_post_meta() without a key returns the meta cache verbatim,
				// so a value stored as an array arrives serialized - the exact
				// shape observed in production (an SEO plugin's schema template).
				'schema_blob'   => array( self::SERIALIZED_META_VALUE ),
				// Multi-value key mixing a real value with a serialized one.
				'mixed_key'     => array( 'plain-value', self::SERIALIZED_META_VALUE ),
				// Not underscore prefixed, but declared protected by a plugin
				// through the core is_protected_meta filter.
				'plugin_secret' => array( 'declared-protected' ),
			)
		);
	}

	/**
	 * TC-14 on the author archive: is_author() reports what the query matched, not
	 * that $authordata was set up. The keys must be OMITTED when it is missing -
	 * the previous code emitted 0 / '' placeholders a GTM trigger reads as a real
	 * author (the same class already fixed for the singular post variables).
	 */
	public function test_author_archive_without_authordata_omits_author_variables(): void {
		Functions\when( 'is_archive' )->justReturn( true );
		Functions\when( 'is_author' )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		unset( $GLOBALS['authordata'] );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test-only: promotes the reported PHP warning to a test failure; restored in finally.
		set_error_handler(
			static function ( int $errno, string $errstr ): bool {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only exception; the message is reported by PHPUnit, never rendered as HTML.
				throw new \ErrorException( $errstr, 0, $errno );
			},
			E_WARNING | E_NOTICE
		);

		try {
			$data_layer = $module->add_datalayer_data( array() );
		} finally {
			restore_error_handler();
		}

		$this->assertArrayNotHasKey( 'pagePostAuthorID', $data_layer );
		$this->assertArrayNotHasKey( 'pagePostAuthor', $data_layer );
	}

	/**
	 * The positive half: with $authordata present both keys are emitted, and the
	 * id is an int like the singular path (JSON number, not a numeric string).
	 */
	public function test_author_archive_with_authordata_emits_typed_author_variables(): void {
		Functions\when( 'is_archive' )->justReturn( true );
		Functions\when( 'is_author' )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_the_author' )->justReturn( 'Jane Doe' );

		// A numeric-string ID, as WP_User exposes it, so the (int) cast is proven.
		$GLOBALS['authordata'] = (object) array( 'ID' => '7' );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		unset( $GLOBALS['authordata'] );

		$this->assertSame( 7, $data_layer['pagePostAuthorID'] );
		$this->assertSame( 'Jane Doe', $data_layer['pagePostAuthor'] );
	}

	public function test_modified_date_family(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_modified_date' )->alias(
			// 'U' returns a WP-realistic numeric string; the module types it (int).
			static function ( string $format = '' ): string {
				return 'U' === $format ? '1753228800' : 'MOD:' . $format;
			}
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_MODIFIEDDATE => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'MOD:', $data_layer['pageModifiedDate'] );
		$this->assertSame( 'MOD:Y', $data_layer['pageModifiedDateYear'] );
		$this->assertSame( 'MOD:c', $data_layer['pageModifiedDateIso'] );
		$this->assertSame( 1753228800, $data_layer['pageModifiedDateUnix'], 'The Unix timestamp is typed int at source.' );
	}

	public function test_content_age_in_days(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_post_time' )->justReturn( time() - ( 5 * DAY_IN_SECONDS ) );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => false,
				GTM4WP_OPTION_INCLUDE_CONTENTAGE => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 5, $data_layer['pageContentAgeDays'] );
	}

	public function test_comment_count_and_status(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_comments_number' )->justReturn( '5' );
		Functions\when( 'comments_open' )->justReturn( true );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_COMMENTCOUNT => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 5, $data_layer['pageCommentCount'] );
		$this->assertSame( 'open', $data_layer['pageCommentStatus'] );
	}

	public function test_layout_and_structure_variables(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_page_template_slug' )->justReturn( 'template-landing.php' );
		Functions\when( 'has_post_thumbnail' )->justReturn( true );
		Functions\when( 'get_post_ancestors' )->justReturn( array( 12, 5 ) );
		Functions\when( 'is_sticky' )->justReturn( true );

		$GLOBALS['post'] = (object) array(
			'ID'          => 42,
			'post_parent' => 12,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE      => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES    => false,
				GTM4WP_OPTION_INCLUDE_TAGS          => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR        => false,
				GTM4WP_OPTION_INCLUDE_PAGETEMPLATE  => true,
				GTM4WP_OPTION_INCLUDE_FEATUREDIMAGE => true,
				GTM4WP_OPTION_INCLUDE_PAGEHIERARCHY => true,
				GTM4WP_OPTION_INCLUDE_POSTSTICKY    => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'template-landing.php', $data_layer['pageTemplate'] );
		$this->assertTrue( $data_layer['pageHasFeaturedImage'] );
		$this->assertSame( 12, $data_layer['pageParentID'] );
		$this->assertSame( 2, $data_layer['pageDepth'] );
		$this->assertTrue( $data_layer['pagePostSticky'] );
	}

	public function test_page_template_defaults_when_empty(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_page_template_slug' )->justReturn( '' );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE     => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES   => false,
				GTM4WP_OPTION_INCLUDE_TAGS         => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR       => false,
				GTM4WP_OPTION_INCLUDE_PAGETEMPLATE => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'default', $data_layer['pageTemplate'] );
	}

	public function test_primary_category_from_yoast_meta(): void {
		Functions\when( 'has_term' )->justReturn( true ); // The stored primary term is still assigned (#655).
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key ) {
				return '_yoast_wpseo_primary_category' === $key ? '9' : '';
			}
		);
		Functions\when( 'get_term' )->justReturn(
			new \WP_Term(
				array(
					'term_id' => 9,
					'slug'    => 'guides',
					'name'    => 'Guides',
				)
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE        => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES      => false,
				GTM4WP_OPTION_INCLUDE_TAGS            => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR          => false,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'guides', $data_layer['pagePrimaryCategory'] );
		$this->assertSame( 'Guides', $data_layer['pagePrimaryCategoryName'] );
	}

	public function test_primary_category_name_arrives_as_typed_not_as_stored(): void {
		Functions\when( 'has_term' )->justReturn( true ); // The stored primary term is still assigned (#655).
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key ) {
				return '_yoast_wpseo_primary_category' === $key ? '9' : '';
			}
		);
		Functions\when( 'get_term' )->justReturn(
			new \WP_Term(
				array(
					'term_id' => 9,
					'slug'    => 'tips-tricks',
					'name'    => 'Tips &amp; Tricks',
				)
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE        => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES      => false,
				GTM4WP_OPTION_INCLUDE_TAGS            => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR          => false,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Tips & Tricks', $data_layer['pagePrimaryCategoryName'] );
		$this->assertStringNotContainsString( '&amp;', $data_layer['pagePrimaryCategoryName'] );
		$this->assertSame( 'tips-tricks', $data_layer['pagePrimaryCategory'], 'The slug is never encoded and is left alone.' );
	}

	public function test_primary_category_falls_back_to_first_category(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn(
			array( (object) array( 'term_id' => 3 ) )
		);
		Functions\when( 'get_term' )->justReturn(
			new \WP_Term(
				array(
					'term_id' => 3,
					'slug'    => 'news',
					'name'    => 'News',
				)
			)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE        => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES      => false,
				GTM4WP_OPTION_INCLUDE_TAGS            => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR          => false,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'news', $data_layer['pagePrimaryCategory'] );
		$this->assertSame( 'News', $data_layer['pagePrimaryCategoryName'] );
	}

	public function test_page_language_falls_back_to_site_locale(): void {
		Functions\when( 'get_locale' )->justReturn( 'en_US' );

		$module = $this->make_module( array( GTM4WP_OPTION_INCLUDE_PAGELANGUAGE => true ) );

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'en_US', $data_layer['pageLanguage'] );
	}

	// ---------------------------------------------------------------------
	// Master-language output (issue #145). resolve_default_language_*_id()
	// swaps the current-language post/term for its default-language
	// equivalent, so pageTitle / pageCategory / pageAttributes / pagePostTerms
	// report the master values. The feature is opt-in and supports BOTH WPML
	// and Polylang, guarded the same way as the pageLanguage detection.
	//
	// ORDERING NOTE: the Polylang case defines pll_* through Brain Monkey,
	// which leaves function_exists() reporting them process-wide thereafter
	// (see the PublishPress note at the bottom). It is therefore the LAST of
	// this group, so the "neither active", WPML, off and filter cases (which
	// require pll_* to be undefined, or exercise the WPML path that returns
	// before the Polylang branch) all run first.
	// ---------------------------------------------------------------------

	/**
	 * Stubs a singular request whose language-dependent values the
	 * master-language tests drive. Term ids 30/55/70 (current language) map to
	 * 3/5/7 (default language) through whichever plugin the test activates;
	 * get_term() returns the master term for those default ids.
	 *
	 * @return void
	 */
	private function stub_master_language_singular(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		// The singular sinks are null-gated on get_post() since the RI-13 pass
		// (setUp aliases get_post() to this global; tearDown unsets it).
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'wp_title' )->justReturn( 'CURRENT_TITLE' );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		// #651: the master title is read from the master post itself.
		Functions\when( 'get_post' )->alias(
			static fn ( $id = null ) => 8 === (int) $id ? new \WP_Post( array( 'ID' => 8, 'post_title' => 'Master title' ) ) : ( $GLOBALS['post'] ?? null ) // phpcs:ignore
		);
		Functions\when( 'get_the_category' )->justReturn(
			array(
				new \WP_Term(
					array(
						'term_id' => 30,
						'slug'    => 'cat-current',
					)
				),
			)
		);
		Functions\when( 'get_the_tags' )->justReturn(
			array(
				new \WP_Term(
					array(
						'term_id' => 55,
						'slug'    => 'tag-current',
					)
				),
			)
		);
		Functions\when( 'get_term' )->alias(
			static function ( $id ) {
				$master = array(
					3 => array(
						'slug' => 'cat-master',
						'name' => 'Cat master',
					),
					5 => array(
						'slug' => 'tag-master',
						'name' => 'Tag master',
					),
					7 => array(
						'slug' => 'genre-master',
						'name' => 'Genre master',
					),
				);
				if ( isset( $master[ (int) $id ] ) ) {
					return new \WP_Term(
						array(
							'term_id' => (int) $id,
							'slug'    => $master[ (int) $id ]['slug'],
							'name'    => $master[ (int) $id ]['name'],
						)
					);
				}
				return null;
			}
		);
	}

	/**
	 * Stored options that enable the language-dependent sinks (title, category,
	 * tags) so a test can assert the master vs. current value for each.
	 *
	 * @param bool $master_on Whether the master-language option is enabled.
	 * @return array<string, mixed>
	 */
	private function master_language_options( bool $master_on ): array {
		return array(
			GTM4WP_OPTION_INCLUDE_MASTERLANGUAGE => $master_on,
			GTM4WP_OPTION_INCLUDE_POSTTITLE      => true,
			GTM4WP_OPTION_INCLUDE_POSTTYPE       => false,
			GTM4WP_OPTION_INCLUDE_CATEGORIES     => true,
			GTM4WP_OPTION_INCLUDE_TAGS           => true,
			GTM4WP_OPTION_INCLUDE_AUTHOR         => false,
			GTM4WP_OPTION_INCLUDE_AUTHORID       => false,
		);
	}

	/**
	 * With the option OFF but WPML active, nothing is resolved: the current
	 * (translated) title / category / tag values pass through unchanged. The
	 * WPML filters are mocked to return DIFFERENT (master) ids, so if the
	 * opt-in gate were broken the master values would appear and this test
	 * would fail. Proves the feature is opt-in.
	 */
	public function test_master_language_off_leaves_translated_values_unchanged(): void {
		$this->stub_master_language_singular();

		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $id ) {
				$map = array(
					42 => 8,
					30 => 3,
					55 => 5,
				);
				return $map[ (int) $id ] ?? $id;
			}
		);

		$module     = $this->make_module( $this->master_language_options( false ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'CURRENT_TITLE', $data_layer['pageTitle'] );
		$this->assertSame( array( 'cat-current' ), $data_layer['pageCategory'] );
		$this->assertSame( array( 'tag-current' ), $data_layer['pageAttributes'] );
	}

	/**
	 * With the option ON but no multilingual plugin active, resolution yields
	 * the same id, so every value falls back to the current behavior
	 * unchanged (the "neither plugin active" branch of the feature).
	 */
	public function test_master_language_on_without_plugin_falls_back_unchanged(): void {
		$this->stub_master_language_singular();

		// No WPML filter is registered; make Polylang report no default language
		// so its branch is a clean no-op (pll_* may be defined process-wide by a
		// prior test's Brain Monkey stub - see the ORDERING NOTE above).
		Functions\when( 'pll_default_language' )->justReturn( false );

		$module     = $this->make_module( $this->master_language_options( true ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'CURRENT_TITLE', $data_layer['pageTitle'] );
		$this->assertSame( array( 'cat-current' ), $data_layer['pageCategory'] );
		$this->assertSame( array( 'tag-current' ), $data_layer['pageAttributes'] );
	}

	/**
	 * WPML active + option ON: the post title, category slug and tag slug are
	 * resolved to the site's default language through wpml_default_language +
	 * wpml_object_id (the fourth `true` arg returns the original when there is
	 * no translation). Element type is the post type for the post and the
	 * taxonomy for the terms, per the WPML coding API.
	 */
	public function test_master_language_outputs_wpml_default_language_values(): void {
		$this->stub_master_language_singular();

		// WPML is detected exactly like the pageLanguage option: the presence
		// of the wpml_current_language filter.
		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $id ) {
				// Current-language id => default-language id.
				$map = array(
					42 => 8,
					30 => 3,
					55 => 5,
				);
				return $map[ (int) $id ] ?? $id;
			}
		);

		$module     = $this->make_module( $this->master_language_options( true ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Master title | ', $data_layer['pageTitle'], 'The wp_title() shape of the default path (#651).' );
		$this->assertSame( array( 'cat-master' ), $data_layer['pageCategory'] );
		$this->assertSame( array( 'tag-master' ), $data_layer['pageAttributes'] );
	}

	/**
	 * WPML's "Adjust IDs for multilingual functionality" rewrites a term read to
	 * the current language, so reading the default-language term on a German
	 * page returns the German term (reported by the WPML team, U212). The read
	 * must run with WPML switched to the default language, then switch back.
	 * get_term() here models that adjustment; the older stub returned the master
	 * term in every language and hid the defect (UC-3).
	 */
	public function test_master_language_term_reads_run_in_the_default_language_under_wpml_id_adjustment(): void {
		$this->stub_master_language_singular();
		$lang = $this->model_wpml_id_adjustment( 'de' );

		$options = $this->master_language_options( true ) + array( GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true );
		Functions\when( 'has_term' )->justReturn( true );
		Functions\when( 'get_post_meta' )->alias(
			static fn ( $id, $key ) => '_yoast_wpseo_primary_category' === $key ? '30' : ''
		);

		$data_layer = $this->make_module( $options )->add_datalayer_data( array() );

		$this->assertSame( array( 'cat-master' ), $data_layer['pageCategory'] );
		$this->assertSame( array( 'tag-master' ), $data_layer['pageAttributes'] );
		$this->assertSame( 'cat-master', $data_layer['pagePrimaryCategory'] );
		$this->assertSame( 'de', $lang->current, 'The page language must be restored after every read.' );
	}

	/**
	 * Models WPML on a non-default-language page: the current language is
	 * switchable through wpml_switch_language, and get_term() returns a master
	 * term (3 or 5) as its current-language translation unless WPML is switched
	 * to 'en'.
	 *
	 * @param string $page_language The language of the page.
	 * @return object{current: string}
	 */
	private function model_wpml_id_adjustment( string $page_language ): object {
		$lang = (object) array( 'current' => $page_language );

		add_filter( 'wpml_current_language', static fn () => $lang->current );
		Filters\expectApplied( 'wpml_current_language' )->zeroOrMoreTimes()->andReturnUsing( static fn () => $lang->current );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $id ) {
				$map = array(
					42 => 8,
					30 => 3,
					55 => 5,
				);
				return $map[ (int) $id ] ?? $id;
			}
		);
		\Brain\Monkey\Actions\expectDone( 'wpml_switch_language' )->zeroOrMoreTimes()->whenHappen(
			static function ( $to ) use ( $lang ) {
				$lang->current = $to;
			}
		);

		$terms = array(
			3 => array( 'cat-master', 'cat-current' ),
			5 => array( 'tag-master', 'tag-current' ),
		);
		Functions\when( 'get_term' )->alias(
			static function ( $id ) use ( $lang, $terms ) {
				if ( ! isset( $terms[ (int) $id ] ) ) {
					return null;
				}
				$slug = 'en' === $lang->current ? $terms[ (int) $id ][0] : $terms[ (int) $id ][1];

				return new \WP_Term(
					array(
						'term_id' => (int) $id,
						'slug'    => $slug,
						'name'    => $slug,
					)
				);
			}
		);

		return $lang;
	}

	/**
	 * The primary category (Yoast/Rank Math or first assigned) is resolved to
	 * the default language too when the master-language option is on (issue #145
	 * broadening). WPML here maps the current primary term 30 to master term 3.
	 */
	public function test_master_language_resolves_primary_category(): void {
		Functions\when( 'has_term' )->justReturn( true ); // The stored primary term is still assigned (#655).
		Functions\when( 'is_singular' )->justReturn( true );
		// The primary-category sink is null-gated on get_post() (RI-13).
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_meta' )->alias(
			static fn ( $id, $key ) => '_yoast_wpseo_primary_category' === $key ? '30' : ''
		);

		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static fn ( $id ) => 30 === (int) $id ? 3 : $id
		);
		Functions\when( 'get_term' )->alias(
			static fn ( $id ) => 3 === (int) $id
				? new \WP_Term(
					array(
						'term_id' => 3,
						'slug'    => 'news-master',
						'name'    => 'News master',
					)
				)
				: new \WP_Term(
					array(
						'term_id' => (int) $id,
						'slug'    => 'news-current',
						'name'    => 'News current',
					)
				)
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_MASTERLANGUAGE  => true,
				GTM4WP_OPTION_INCLUDE_POSTTYPE        => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES      => false,
				GTM4WP_OPTION_INCLUDE_TAGS            => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR          => false,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'news-master', $data_layer['pagePrimaryCategory'] );
		$this->assertSame( 'News master', $data_layer['pagePrimaryCategoryName'] );
	}

	/**
	 * When the master-language resolution lands on a term that no longer exists
	 * (deleted master category, or a stale WPML mapping), get_term() returns
	 * null and the pagePrimaryCategory* keys are OMITTED - the house RI-13
	 * shape: omission, never ''/null placeholders, and no warning. Pinned as
	 * the intended behavior (a GTM trigger may test key presence); note the
	 * sibling localized_term_field() falls back to the current-language value
	 * instead - that asymmetry is deliberate-until-decided and routed to
	 * /code-review as an observation.
	 */
	public function test_master_language_primary_category_is_omitted_when_the_master_term_is_gone(): void {
		Functions\when( 'has_term' )->justReturn( true ); // The stored primary term is still assigned (#655).
		Functions\when( 'is_singular' )->justReturn( true );
		$GLOBALS['post'] = (object) array( 'ID' => 42 );
		Functions\when( 'get_the_ID' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_post_meta' )->alias(
			static fn ( $id, $key ) => '_yoast_wpseo_primary_category' === $key ? '30' : ''
		);

		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static fn ( $id ) => 30 === (int) $id ? 3 : $id
		);
		Functions\when( 'get_term' )->justReturn( null );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_MASTERLANGUAGE  => true,
				GTM4WP_OPTION_INCLUDE_POSTTYPE        => true,
				GTM4WP_OPTION_INCLUDE_CATEGORIES      => false,
				GTM4WP_OPTION_INCLUDE_TAGS            => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR          => false,
				GTM4WP_OPTION_INCLUDE_PRIMARYCATEGORY => true,
			)
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test-only warning trap.
		set_error_handler(
			static function ( $errno, $errstr ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only.
				throw new \RuntimeException( $errstr );
			},
			E_WARNING | E_NOTICE
		);

		try {
			$data_layer = $module->add_datalayer_data( array() );
		} finally {
			restore_error_handler();
		}

		$this->assertArrayNotHasKey( 'pagePrimaryCategory', $data_layer );
		$this->assertArrayNotHasKey( 'pagePrimaryCategoryName', $data_layer );
		// The gate is scoped: the global-independent keys still emit.
		$this->assertSame( 'post', $data_layer['pagePostType'] );
	}

	/**
	 * The resolved id is filterable so integrators can support other
	 * multilingual plugins. With no plugin active, a third party using the
	 * gtm4wp_master_language_term_id filter alone drives the category to its
	 * master term. Proves "keep it filterable".
	 */
	public function test_master_language_term_id_filter_drives_resolution(): void {
		$this->stub_master_language_singular();

		// No WPML/Polylang resolution here - only the filter changes the id.
		Functions\when( 'pll_default_language' )->justReturn( false );

		Filters\expectApplied( 'gtm4wp_master_language_term_id' )->zeroOrMoreTimes()->andReturnUsing(
			static fn ( $resolved, $id ) => 30 === (int) $id ? 3 : $resolved
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_MASTERLANGUAGE => true,
				GTM4WP_OPTION_INCLUDE_POSTTITLE      => false,
				GTM4WP_OPTION_INCLUDE_POSTTYPE       => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES     => true,
				GTM4WP_OPTION_INCLUDE_TAGS           => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR         => false,
				GTM4WP_OPTION_INCLUDE_AUTHORID       => false,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( array( 'cat-master' ), $data_layer['pageCategory'] );
	}

	/**
	 * Polylang active + option ON: the post (pll_get_post), category and tag
	 * (pll_get_term) and a CUSTOM taxonomy term are resolved to the default
	 * language returned by pll_default_language(). Placed last as a courtesy,
	 * but correctness does NOT depend on ordering: defining pll_* does leak
	 * function_exists() process-wide (TS-16), and every case that could be
	 * affected defends itself - the off-gates short-circuit before the branch,
	 * the WPML-active cases never reach the Polylang leg, and the no-plugin
	 * case stubs pll_default_language to false explicitly. Verified under
	 * --order-by=random.
	 */
	/**
	 * #651: the master title is built like wp_title() builds a singular title,
	 * so get_the_title()'s "Protected:"/"Private:" prefixes never appear, a
	 * front page keeps wp_title() (it is empty there), and a master post that
	 * cannot be loaded leaves the default value (RI-13).
	 */
	public function test_master_language_title_keeps_the_wp_title_shape_and_its_fallbacks(): void {
		$this->stub_master_language_singular();
		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing( static fn ( $id ) => 42 === (int) $id ? 8 : $id );
		Functions\when( 'get_the_title' )->justReturn( 'Protected: Master title' );

		$module = $this->make_module( $this->master_language_options( true ) );
		$this->assertSame( 'Master title | ', $module->add_datalayer_data( array() )['pageTitle'] );

		Functions\when( 'is_front_page' )->justReturn( true );
		$this->assertSame( 'CURRENT_TITLE', $module->add_datalayer_data( array() )['pageTitle'] );

		Functions\when( 'is_front_page' )->justReturn( false );
		// The master post cannot be loaded; the current post still can.
		Functions\when( 'get_post' )->alias(
			static function ( $id = null ) {
				return null === $id ? ( $GLOBALS['post'] ?? null ) : null;
			}
		);
		$this->assertSame( 'CURRENT_TITLE', $module->add_datalayer_data( array() )['pageTitle'] );
	}

	public function test_master_language_outputs_polylang_default_language_values(): void {
		$this->stub_master_language_singular();

		// Polylang is detected exactly like the pageLanguage option: its
		// pll_* functions existing (and the wpml_current_language filter absent).
		Functions\when( 'pll_default_language' )->justReturn( 'en' );
		Functions\when( 'pll_get_post' )->alias(
			static fn ( $id ): int => 42 === (int) $id ? 8 : 0
		);
		Functions\when( 'pll_get_term' )->alias(
			static function ( $id ): int {
				$map = array(
					30 => 3,
					55 => 5,
					70 => 7,
				);
				return $map[ (int) $id ] ?? 0;
			}
		);

		// Custom-taxonomy term for the pagePostTerms sink.
		Functions\when( 'get_object_taxonomies' )->justReturn( array( 'genre' ) );
		Functions\when( 'get_the_terms' )->alias(
			static fn ( $post_id, $taxonomy ) => 'genre' === $taxonomy
				? array(
					new \WP_Term(
						array(
							'term_id' => 70,
							'name'    => 'Genre current',
						)
					),
				)
				: false
		);
		Functions\when( 'get_post_meta' )->justReturn( array() );

		$GLOBALS['post'] = (object) array(
			'ID'          => 42,
			'post_author' => 7,
		);

		$options                                       = $this->master_language_options( true );
		$options[ GTM4WP_OPTION_INCLUDE_POSTTERMLIST ] = true;

		$module     = $this->make_module( $options );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Master title | ', $data_layer['pageTitle'], 'The wp_title() shape of the default path (#651).' );
		$this->assertSame( array( 'cat-master' ), $data_layer['pageCategory'] );
		$this->assertSame( array( 'tag-master' ), $data_layer['pageAttributes'] );
		// Custom taxonomy term names are resolved to the default language too.
		$this->assertSame( array( 'Genre master' ), $data_layer['pagePostTerms']['genre'] );
	}

	public function test_404_page_type(): void {
		Functions\when( 'is_404' )->justReturn( true );

		$module     = $this->make_module();
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( '404-error', $data_layer['pagePostType'] );
	}

	public function test_logged_in_visitor_data(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'              => 3,
				'roles'           => array( 'editor' ),
				'user_email'      => 'user@example.com',
				'user_registered' => '2020-01-01 00:00:00',
				'user_login'      => 'editoruser',
			)
		);
		Functions\when( 'get_current_user_id' )->justReturn( 3 );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_LOGGEDIN  => true,
				GTM4WP_OPTION_INCLUDE_USERROLE  => true,
				GTM4WP_OPTION_INCLUDE_USEREMAIL => true,
				GTM4WP_OPTION_INCLUDE_USERID    => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'logged-in', $data_layer['visitorLoginState'] );
		$this->assertSame( 'editor', $data_layer['visitorType'] );
		$this->assertSame( 'user@example.com', $data_layer['visitorEmail'] );
		$this->assertSame( hash( 'sha256', 'user@example.com' ), $data_layer['visitorEmailHash'] );
		$this->assertSame( 3, $data_layer['visitorId'] );
	}

	public function test_cloudflare_country_code(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'HU';

		$module     = $this->make_module( array( GTM4WP_OPTION_INCLUDE_MISCGEOCF => true ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'HU', $data_layer['geoCloudflareCountryCode'] );

		unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
	}

	/**
	 * Regression for review finding #12 (RI-4): the spoofable HTTP_CF_IPCOUNTRY
	 * value must reach the data layer RAW so the single output sink
	 * (wp_json_encode with the full hex flag set) can escape it for the inline
	 * script. Re-introducing an esc_js()/esc_attr() pre-escape here would
	 * corrupt the value (& -> &amp;, " -> &quot;, < -> &lt;) — this test fails
	 * if that regression returns. The XSS itself is guarded at the sink
	 * (ContainerCodeTest / DataLayerTest); here we pin the "arrives raw" contract.
	 */
	public function test_cloudflare_country_code_is_bounded_to_cloudflares_documented_form(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		$module = $this->make_module( array( GTM4WP_OPTION_INCLUDE_MISCGEOCF => true ) );

		// #314 (RI-18): the header is a claim the visitor can type; anything
		// outside Cloudflare's documented two-character form is omitted, never
		// pre-escaped (#12, RI-4) and never passed through.
		foreach ( array( 'A&"<B', 'A1', '00', 'HUN', 'H', '', ' HU', 'Magyarország', str_repeat( 'AB ', 100 ) ) as $hostile ) {
			$_SERVER['HTTP_CF_IPCOUNTRY'] = $hostile;
			$data_layer                   = $module->add_datalayer_data( array() );

			$this->assertArrayNotHasKey( 'geoCloudflareCountryCode', $data_layer, "Rejected, so omitted: $hostile" );
			$this->assertStringNotContainsString( '&amp;', wp_json_encode( $data_layer ) );
		}

		// Every documented value is accepted, upper-cased: ISO 3166-1 alpha-2,
		// XX (no data) and T1 (Tor).
		$documented = array(
			'HU' => 'HU',
			'hu' => 'HU',
			'XX' => 'XX',
			'T1' => 'T1',
			't1' => 'T1',
		);
		foreach ( $documented as $sent => $reported ) {
			$_SERVER['HTTP_CF_IPCOUNTRY'] = $sent;
			$data_layer                   = $module->add_datalayer_data( array() );

			$this->assertSame( $reported, $data_layer['geoCloudflareCountryCode'] );
		}

		unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
	}

	/**
	 * The GTM4WP_OPTION_INCLUDE_VISITOR_IP branch was previously untested at the
	 * module level (VisitorIp::get() is covered in isolation by VisitorIpTest,
	 * but its integration into the data layer was not). Proves the branch wires
	 * the validated IP into visitorIP raw (finding #12 sibling; TS-10 branch).
	 */
	public function test_visitor_ip_added_to_data_layer(): void {
		Functions\when( 'wp_unslash' )->returnArg();

		// A public, non-reserved IP passes VisitorIp::get()'s FILTER_VALIDATE_IP.
		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';

		$module     = $this->make_module( array( GTM4WP_OPTION_INCLUDE_VISITOR_IP => true ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( '8.8.8.8', $data_layer['visitorIP'] );

		unset( $_SERVER['REMOTE_ADDR'] );
	}

	public function test_visitor_ip_absent_when_option_disabled(): void {
		Functions\when( 'wp_unslash' )->returnArg();

		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';

		$module     = $this->make_module( array( GTM4WP_OPTION_INCLUDE_VISITOR_IP => false ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'visitorIP', $data_layer );

		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * #312 (RI-13, the #277 straggler): a site behind a proxy with no custom
	 * header sees a private REMOTE_ADDR, so no address can be determined. The
	 * key is then omitted on the classic tier as it is on the cache-safe tier,
	 * never reported as an empty string.
	 */
	public function test_visitor_ip_omitted_when_no_address_can_be_determined(): void {
		Functions\when( 'wp_unslash' )->returnArg();

		$_SERVER['REMOTE_ADDR'] = '192.168.1.10';

		$module     = $this->make_module( array( GTM4WP_OPTION_INCLUDE_VISITOR_IP => true ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'visitorIP', $data_layer, 'A private peer with no header yields no address: omit, do not report "".' );

		unset( $_SERVER['REMOTE_ADDR'] );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'visitorIP', $data_layer, 'No REMOTE_ADDR at all: omitted too.' );
	}

	public function test_disabled_options_produce_empty_data_layer(): void {
		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => false,
			)
		);

		$this->assertSame( array(), $module->add_datalayer_data( array() ) );
	}

	/**
	 * Stored options that turn on every visitor/session field this test class
	 * exercises for the cache-safe on/off pair, plus the given cache-safe flag.
	 *
	 * @param bool $cache_safe Whether the cache-safe data layer is enabled.
	 * @return array<string, mixed>
	 */
	private function all_visitor_fields_on( bool $cache_safe ): array {
		return array(
			GTM4WP_OPTION_CACHE_SAFE_DATALAYER => $cache_safe,
			GTM4WP_OPTION_INCLUDE_LOGGEDIN     => true,
			GTM4WP_OPTION_INCLUDE_USERROLE     => true,
			GTM4WP_OPTION_INCLUDE_USEREMAIL    => true,
			GTM4WP_OPTION_INCLUDE_USERID       => true,
			GTM4WP_OPTION_INCLUDE_VISITOR_IP   => true,
			GTM4WP_OPTION_INCLUDE_MISCGEOCF    => true,
			GTM4WP_OPTION_INCLUDE_SEARCHDATA   => true,
		);
	}

	/**
	 * Puts the request into a state where every gated visitor field WOULD be
	 * populated (search page, logged-in user, spoofable IP/referrer/CF headers),
	 * so a cache-safe test proves the gate suppresses them rather than the data
	 * merely being absent. The header values carry break-out characters so the
	 * "nothing leaks" assertion is meaningful (TC-5 hostile input).
	 *
	 * @return void
	 */
	private function arrange_hostile_visitor_request(): void {
		Functions\when( 'is_search' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $options = 0, $depth = 512 ) {
				return json_encode( $data, $options, $depth ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		Functions\when( 'get_search_query' )->justReturn( 'SEARCH_MARKER"&<x' );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'              => 3,
				'roles'           => array( 'administrator' ),
				'user_email'      => 'editor@example.com',
				'user_registered' => '2020-01-01 00:00:00',
				'user_login'      => 'EDITOR_MARKER',
			)
		);
		Functions\when( 'get_current_user_id' )->justReturn( 3 );

		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		// A VALID code (#314 rejects anything else), unique in the fixture so
		// its absence below still proves the cache-safe withholding.
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'ZQ';
		$_SERVER['HTTP_REFERER']      = 'https://evil.example/?REF_MARKER="><script>';

		$GLOBALS['wp_query']->post_count = 5;
	}

	/**
	 * Issue #398 (1b): with the cache-safe data layer ON, none of the visitor /
	 * session specific fields — logged-in user data, visitor IP, Cloudflare
	 * country, and the server copies of the search term / referrer — may be
	 * rendered into the (cacheable) HTML. The URL-scoped search-results count and
	 * page type stay. A hostile IP/referrer/CF header proves nothing leaks.
	 */
	public function test_cache_safe_on_omits_all_visitor_and_pii_fields(): void {
		$this->arrange_hostile_visitor_request();

		$module     = $this->make_module( $this->all_visitor_fields_on( true ) );
		$data_layer = $module->add_datalayer_data( array() );

		// URL/content-scoped search data is still safe to cache.
		$this->assertSame( 'search-results', $data_layer['pagePostType'] );
		$this->assertSame( 5, $data_layer['siteSearchResults'] );

		// Every visitor/session field is withheld from the cacheable HTML.
		foreach (
			array(
				'visitorLoginState',
				'visitorType',
				'visitorEmail',
				'visitorEmailHash',
				'visitorRegistrationDate',
				'visitorUsername',
				'visitorId',
				'visitorIP',
				'geoCloudflareCountryCode',
				'siteSearchTerm',
				'siteSearchFrom',
			) as $withheld
		) {
			$this->assertArrayNotHasKey( $withheld, $data_layer, "'{$withheld}' must not be rendered into cacheable HTML when cache-safe mode is on." );
		}

		// Nothing visitor-specific leaks anywhere in the compiled data layer, not
		// even a spoofed header value hiding inside another field.
		$serialized = wp_json_encode( $data_layer );
		$this->assertStringNotContainsString( 'SEARCH_MARKER', $serialized );
		$this->assertStringNotContainsString( 'EDITOR_MARKER', $serialized );
		$this->assertStringNotContainsString( 'editor@example.com', $serialized );
		$this->assertStringNotContainsString( '"ZQ"', $serialized );
		$this->assertStringNotContainsString( 'REF_MARKER', $serialized );
		$this->assertStringNotContainsString( '8.8.8.8', $serialized );
	}

	/**
	 * Issue #398 negative case: with the cache-safe data layer OFF (the default),
	 * every server-rendered visitor field is produced exactly as before, so
	 * turning the mode off restores today's behavior with no change.
	 */
	public function test_cache_safe_off_keeps_rendering_visitor_fields(): void {
		$this->arrange_hostile_visitor_request();

		$module     = $this->make_module( $this->all_visitor_fields_on( false ) );
		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'logged-in', $data_layer['visitorLoginState'] );
		$this->assertSame( 'administrator', $data_layer['visitorType'] );
		$this->assertSame( 'editor@example.com', $data_layer['visitorEmail'] );
		$this->assertSame( 3, $data_layer['visitorId'] );
		$this->assertSame( '8.8.8.8', $data_layer['visitorIP'] );
		// The header values still reach the data layer raw (the sink escapes them).
		$this->assertSame( 'ZQ', $data_layer['geoCloudflareCountryCode'] );
		$this->assertSame( 'SEARCH_MARKER"&<x', $data_layer['siteSearchTerm'] );
		$this->assertArrayHasKey( 'siteSearchFrom', $data_layer );
	}

	/**
	 * The Tier 1 search fields are handed to the client runtime (under their
	 * existing data layer names) on a search page when cache-safe mode is on.
	 */
	/**
	 * #634/#635 (RI-39): an earlier callback on either filter that forgets to
	 * return hands this module a null; the typed helpers must not fatal.
	 */
	public function test_filter_entry_points_reset_a_non_array_from_an_earlier_callback(): void {
		$module = $this->make_module();

		foreach ( array( null, new \stdClass() ) as $bad ) {
			$this->assertSame( $module->add_datalayer_data( array() ), $module->add_datalayer_data( $bad ) );
			$this->assertSame( array(), $module->declare_visitor_scoped_fields( $bad ) );
		}
	}

	public function test_declare_visitor_scoped_fields_moves_search_fields_client_side(): void {
		Functions\when( 'is_search' )->justReturn( true );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true,
				GTM4WP_OPTION_INCLUDE_SEARCHDATA   => true,
			)
		);

		$fields = $module->declare_visitor_scoped_fields( array() );

		$this->assertCount( 2, $fields );
		$this->assertContainsOnlyInstancesOf( VisitorField::class, $fields );

		$map = array();
		foreach ( $fields as $field ) {
			$this->assertSame( VisitorField::TIER_CLIENT, $field->tier );
			$map[ $field->key ] = $field->client_source;
		}

		$this->assertSame(
			array(
				'siteSearchTerm' => 'searchTerm',
				'siteSearchFrom' => 'searchReferrer',
			),
			$map
		);
	}

	/**
	 * Issue #398 Phase 2: with cache-safe on, the server-only visitor fields (IP,
	 * Cloudflare country, logged-in user data) are declared independent of the page
	 * type — the session endpoint resolves them for the current request — each with
	 * the right tier, cookie gate and a callable resolver. Off a search page, so the
	 * two Tier 1 search fields are NOT among them.
	 */
	public function test_declare_visitor_scoped_fields_registers_tier2_3_server_fields(): void {
		Functions\when( 'is_search' )->justReturn( false );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true,
				GTM4WP_OPTION_INCLUDE_VISITOR_IP   => true,
				GTM4WP_OPTION_INCLUDE_MISCGEOCF    => true,
				GTM4WP_OPTION_INCLUDE_LOGGEDIN     => true,
				GTM4WP_OPTION_INCLUDE_USERROLE     => true,
				GTM4WP_OPTION_INCLUDE_USEREMAIL    => true,
				GTM4WP_OPTION_INCLUDE_USERID       => true,
			)
		);

		$fields = $module->declare_visitor_scoped_fields( array() );

		$by_key = array();
		foreach ( $fields as $field ) {
			$this->assertInstanceOf( VisitorField::class, $field );
			$by_key[ $field->key ] = $field;
		}

		// Tier 2: server-only, constant per session, no cookie gate (once/session).
		$this->assertSame( VisitorField::TIER_SESSION, $by_key['visitorIP']->tier );
		$this->assertSame( '', $by_key['visitorIP']->cookie_gate );
		$this->assertTrue( is_callable( $by_key['visitorIP']->resolver ) );
		$this->assertSame( VisitorField::TIER_SESSION, $by_key['geoCloudflareCountryCode']->tier );

		// Tier 3: logged-in user data, gated on the login companion cookie.
		foreach ( array( 'visitorLoginState', 'visitorType', 'visitorEmail', 'visitorEmailHash', 'visitorId' ) as $key ) {
			$this->assertArrayHasKey( $key, $by_key, "'{$key}' must be declared." );
			$this->assertSame( VisitorField::TIER_ACTION, $by_key[ $key ]->tier );
			$this->assertSame( VisitorDataModule::LOGIN_GATE_COOKIE, $by_key[ $key ]->cookie_gate );
			$this->assertTrue( is_callable( $by_key[ $key ]->resolver ) );
		}

		// Tier 1 search fields are only declared on a search page.
		$this->assertArrayNotHasKey( 'siteSearchTerm', $by_key );
	}

	public function test_declare_visitor_scoped_fields_skips_server_fields_when_options_off(): void {
		Functions\when( 'is_search' )->justReturn( false );

		// Cache-safe on, but every visitor option off (defaults): no server field.
		$module = $this->make_module( array( GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true ) );

		$this->assertSame( array(), $module->declare_visitor_scoped_fields( array() ) );
	}

	public function test_visitor_ip_resolver_returns_validated_ip_or_null(): void {
		Functions\when( 'wp_unslash' )->returnArg();

		$module = $this->make_module( array( GTM4WP_OPTION_INCLUDE_VISITOR_IP => true ) );

		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		$this->assertSame( '8.8.8.8', $module->resolve_visitor_ip() );

		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertNull( $module->resolve_visitor_ip(), 'No IP available resolves to null (omitted).' );
	}

	/**
	 * The Cloudflare-country resolver mirrors the server path: a documented
	 * code arrives upper-cased and unescaped (RI-4), anything else resolves to
	 * null and is omitted (#314) - never entity-escaped, never passed through.
	 */
	public function test_cloudflare_country_resolver_mirrors_the_server_path(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		$module = $this->make_module( array( GTM4WP_OPTION_INCLUDE_MISCGEOCF => true ) );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'A&"<B';
		$this->assertNull( $module->resolve_cloudflare_country(), 'A hostile value is omitted, not escaped.' );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'hu';
		$this->assertSame( 'HU', $module->resolve_cloudflare_country() );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'T1';
		$this->assertSame( 'T1', $module->resolve_cloudflare_country() );

		unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
		$this->assertNull( $module->resolve_cloudflare_country(), 'Absent header resolves to null (omitted).' );
	}

	/**
	 * The identity gate: every logged-in-user resolver returns null for an
	 * anonymous request, so the session endpoint omits it — a logged-out caller
	 * receives no user data.
	 */
	public function test_user_resolvers_return_null_for_anonymous_request(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$module = $this->make_module();

		$this->assertNull( $module->resolve_visitor_login_state() );
		$this->assertNull( $module->resolve_visitor_type() );
		$this->assertNull( $module->resolve_visitor_email() );
		$this->assertNull( $module->resolve_visitor_email_hash() );
		$this->assertNull( $module->resolve_visitor_registration_date() );
		$this->assertNull( $module->resolve_visitor_username() );
		$this->assertNull( $module->resolve_visitor_id() );
	}

	public function test_user_resolvers_return_values_for_logged_in_request(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) array(
				'ID'              => 3,
				'roles'           => array( 'editor', 'shop_manager' ),
				'user_email'      => 'user@example.com',
				'user_registered' => '2020-01-01 00:00:00',
				'user_login'      => 'editoruser',
			)
		);

		$module = $this->make_module();

		$this->assertSame( 'logged-in', $module->resolve_visitor_login_state() );
		$this->assertSame( 'editor,shop_manager', $module->resolve_visitor_type() );
		$this->assertSame( 'user@example.com', $module->resolve_visitor_email() );
		$this->assertSame( hash( 'sha256', 'user@example.com' ), $module->resolve_visitor_email_hash() );
		$this->assertSame( 1577836800, $module->resolve_visitor_registration_date(), '2020-01-01 00:00:00 UTC.' );
		$this->assertSame( 'editoruser', $module->resolve_visitor_username() );
		$this->assertSame( 3, $module->resolve_visitor_id() );
	}

	public function test_declare_visitor_scoped_fields_noop_when_cache_safe_off(): void {
		Functions\when( 'is_search' )->justReturn( true );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_CACHE_SAFE_DATALAYER => false,
				GTM4WP_OPTION_INCLUDE_SEARCHDATA   => true,
			)
		);

		$this->assertSame( array(), $module->declare_visitor_scoped_fields( array() ) );
	}

	public function test_declare_visitor_scoped_fields_noop_off_a_search_page(): void {
		// Cache-safe on and search data on, but not a search results page: the two
		// search fields are only output on is_search(), so nothing is declared.
		Functions\when( 'is_search' )->justReturn( false );

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_CACHE_SAFE_DATALAYER => true,
				GTM4WP_OPTION_INCLUDE_SEARCHDATA   => true,
			)
		);

		$this->assertSame( array(), $module->declare_visitor_scoped_fields( array() ) );
	}

	/**
	 * PublishPress Authors (issue #258): a post with multiple authors emits
	 * pagePostAuthors (names) and pagePostAuthorIDs (IDs) arrays, while the
	 * back-compat single-value vars stay and point at the primary/first author.
	 *
	 * NOTE: stubbing get_multiple_authors() defines the function process-wide and
	 * permanently, so function_exists() reports it thereafter. This class no
	 * longer depends on these tests running last: setUp() declares the function
	 * up front as "no PublishPress authors" (outcome-equivalent to it being
	 * absent), and each PublishPress test overrides it with its own stub. See the
	 * single-author fallback test below for the count() === 1 branch, and
	 * test_no_publishpress_authors_falls_back_to_get_userdata() for the empty
	 * result that stands in for the plugin being inactive (TS-16).
	 */
	public function test_multiple_authors_output_as_arrays_for_publishpress(): void {
		Functions\when( 'is_singular' )->justReturn( true );

		// PublishPress Author objects expose ->display_name and ->ID (a positive
		// WordPress user id, or a negative term id for a guest author). Passed
		// raw so the data layer sink escapes them once and correctly. The first
		// ID is a numeric STRING on purpose (TS-13): PublishPress may expose it
		// that way, and the module must type it (int) at source now that the
		// data layer encode no longer numeric-coerces.
		Functions\when( 'get_multiple_authors' )->justReturn(
			array(
				(object) array(
					'ID'           => '7',
					'display_name' => 'Jane Writer',
				),
				(object) array(
					'ID'           => -12,
					'display_name' => 'Guest & <b>Co</b>',
				),
			)
		);

		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		// Every author is present in the array variables, values raw (the sink
		// hex-encodes them; a re-introduced esc_* pre-escape would corrupt them).
		$this->assertSame( array( 'Jane Writer', 'Guest & <b>Co</b>' ), $data_layer['pagePostAuthors'] );
		$this->assertSame( array( 7, -12 ), $data_layer['pagePostAuthorIDs'] );
		$this->assertStringNotContainsString( '&amp;', $data_layer['pagePostAuthors'][1] );
		$this->assertStringNotContainsString( '&lt;', $data_layer['pagePostAuthors'][1] );

		// Back-compat single-value vars stay, set to the primary/first author.
		$this->assertSame( 'Jane Writer', $data_layer['pagePostAuthor'] );
		$this->assertSame( 7, $data_layer['pagePostAuthorID'] );
	}

	/**
	 * Single-author sourcing (issue #258 / finding #37): when PublishPress reports
	 * exactly ONE author, the single-value vars come from that author - crucially a
	 * GUEST author, whose name is not the WordPress user in $post->post_author that
	 * get_userdata() would return - and neither array variable appears. Before the fix
	 * a single author fell through to get_userdata(), giving the wrong name for a guest.
	 */
	public function test_single_publishpress_author_is_sourced_from_that_author_not_get_userdata(): void {
		Functions\when( 'is_singular' )->justReturn( true );

		Functions\when( 'get_multiple_authors' )->justReturn(
			array(
				(object) array(
					'ID'           => -5,
					'display_name' => 'Guest Writer',
				),
			)
		);
		// The creating WordPress user is a different person; the pre-fix code emitted
		// THIS name/id for a single author, which is wrong for a guest author.
		Functions\when( 'get_userdata' )->justReturn(
			(object) array(
				'ID'           => 7,
				'display_name' => 'Creating User',
			)
		);

		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Guest Writer', $data_layer['pagePostAuthor'], 'The single PublishPress author (a guest) is used, not the creating WP user.' );
		$this->assertSame( -5, $data_layer['pagePostAuthorID'] );
		$this->assertArrayNotHasKey( 'pagePostAuthors', $data_layer, 'No array vars appear for a single author.' );
		$this->assertArrayNotHasKey( 'pagePostAuthorIDs', $data_layer );
	}

	/**
	 * Fallback (finding #37): when PublishPress is active but reports NO authors
	 * (count 0), the plain single-value vars come from get_userdata( post_author ) -
	 * the unchanged behavior, still exercised via the else branch.
	 */
	public function test_no_publishpress_authors_falls_back_to_get_userdata(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_multiple_authors' )->justReturn( array() );
		Functions\when( 'get_userdata' )->justReturn(
			(object) array(
				'ID'           => 7,
				'display_name' => 'Creating User',
			)
		);

		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Creating User', $data_layer['pagePostAuthor'] );
		$this->assertSame( 7, $data_layer['pagePostAuthorID'] );
		$this->assertArrayNotHasKey( 'pagePostAuthors', $data_layer );
		$this->assertArrayNotHasKey( 'pagePostAuthorIDs', $data_layer );
	}

	/**
	 * Fatal on an unresolvable PublishPress author (wordpress.org report
	 * "Critical error on WooCommerce My Account page", 2026-09-08): PublishPress
	 * returns false in place of an author it cannot resolve, which is what deleting
	 * the page's author user produces. is_array() and count() both pass on
	 * array( false ), the entry then reaches read_author_prop( object $author ) and
	 * the TypeError takes the whole page down with "There has been a critical error
	 * on this website".
	 *
	 * Removing the array_filter() in the module makes this test fatal, not fail.
	 * With the guard the list is empty, so the get_userdata() fallback runs; here
	 * the user is gone too, so BOTH author variables are omitted rather than
	 * emitted as "" / 0 placeholders (the null-global-post rule: a GTM trigger may
	 * test for key presence).
	 */
	public function test_unresolvable_publishpress_author_does_not_fatal_and_omits_the_variables(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_multiple_authors' )->justReturn( array( false ) );
		// The author's user account was deleted, so WordPress has nothing either.
		Functions\when( 'get_userdata' )->justReturn( false );

		$GLOBALS['post'] = (object) array(
			'post_author' => 0,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertArrayNotHasKey( 'pagePostAuthor', $data_layer, 'An unresolvable author is omitted, not emitted as an empty string.' );
		$this->assertArrayNotHasKey( 'pagePostAuthorID', $data_layer, 'An unresolvable author id is omitted, not emitted as 0.' );
		$this->assertArrayNotHasKey( 'pagePostAuthors', $data_layer );
		$this->assertArrayNotHasKey( 'pagePostAuthorIDs', $data_layer );
	}

	/**
	 * Same guard, the other half: when every PublishPress entry is unresolvable but
	 * the WordPress user behind the post still exists, the filtered list is empty and
	 * the request takes the get_userdata() fallback, exactly as an inactive
	 * PublishPress does. This is the assertion that pins the fix to filtering BEFORE
	 * the count() test rather than skipping inside the loop.
	 */
	public function test_all_unresolvable_publishpress_authors_fall_back_to_get_userdata(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_multiple_authors' )->justReturn( array( false, false ) );
		Functions\when( 'get_userdata' )->justReturn(
			(object) array(
				'ID'           => 7,
				'display_name' => 'Creating User',
			)
		);

		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Creating User', $data_layer['pagePostAuthor'] );
		$this->assertSame( 7, $data_layer['pagePostAuthorID'] );
		$this->assertArrayNotHasKey( 'pagePostAuthors', $data_layer, 'Two unresolvable entries are not two authors.' );
		$this->assertArrayNotHasKey( 'pagePostAuthorIDs', $data_layer );
	}

	/**
	 * A real author next to an unresolvable one: the false is dropped and the single
	 * real author is used, with NO array variables. Skipping the entry inside the
	 * loop instead of filtering the list would leave the count at 2 here, so the
	 * module would announce two authors and emit pagePostAuthors / pagePostAuthorIDs
	 * for one. That is what these two assertArrayNotHasKey calls pin.
	 */
	public function test_unresolvable_author_is_dropped_from_the_publishpress_list(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_multiple_authors' )->justReturn(
			array(
				false,
				(object) array(
					'ID'           => '7',
					'display_name' => 'Jane Writer',
				),
			)
		);
		Functions\when( 'get_userdata' )->justReturn(
			(object) array(
				'ID'           => 99,
				'display_name' => 'Creating User',
			)
		);

		$GLOBALS['post'] = (object) array(
			'post_author' => 99,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Jane Writer', $data_layer['pagePostAuthor'], 'The surviving PublishPress author is used, not the creating WP user.' );
		$this->assertSame( 7, $data_layer['pagePostAuthorID'] );
		$this->assertArrayNotHasKey( 'pagePostAuthors', $data_layer, 'One real author plus one unresolvable entry is a single author.' );
		$this->assertArrayNotHasKey( 'pagePostAuthorIDs', $data_layer );
	}

	/**
	 * #43: a real PublishPress Author resolves display_name/ID through __get() and
	 * may not implement __isset(). The old isset()-based read would report false and
	 * blank every author; read_author_prop() must still read the value through
	 * __get(). This stub mirrors that object shape (magic __get, NO __isset).
	 */
	public function test_publishpress_author_value_is_read_through_magic_get_without_isset(): void {
		Functions\when( 'is_singular' )->justReturn( true );

		$magic_author = new class() {
			/**
			 * Backing store the magic getter reads (not exposed as real properties).
			 *
			 * @var array<string, mixed>
			 */
			private array $data = array(
				'display_name' => 'Magic Guest',
				'ID'           => -9,
			);

			public function __get( $name ) {
				return $this->data[ $name ] ?? null;
			}
			// Deliberately NO __isset(): isset( $author->display_name ) is false here,
			// exactly the case the fix must survive.
		};

		Functions\when( 'get_multiple_authors' )->justReturn( array( $magic_author ) );
		Functions\when( 'get_userdata' )->justReturn(
			(object) array(
				'ID'           => 7,
				'display_name' => 'Creating User',
			)
		);

		$GLOBALS['post'] = (object) array(
			'post_author' => 7,
			'ID'          => 42,
		);

		$module = $this->make_module(
			array(
				GTM4WP_OPTION_INCLUDE_POSTTYPE   => false,
				GTM4WP_OPTION_INCLUDE_CATEGORIES => false,
				GTM4WP_OPTION_INCLUDE_TAGS       => false,
				GTM4WP_OPTION_INCLUDE_AUTHOR     => true,
				GTM4WP_OPTION_INCLUDE_AUTHORID   => true,
			)
		);

		$data_layer = $module->add_datalayer_data( array() );

		$this->assertSame( 'Magic Guest', $data_layer['pagePostAuthor'], 'The __get value is read even though __isset() is absent.' );
		$this->assertSame( -9, $data_layer['pagePostAuthorID'] );
	}
}
