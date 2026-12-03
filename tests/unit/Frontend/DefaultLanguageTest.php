<?php
/**
 * Unit tests for the shared default (master) language resolver.
 *
 * @package GTM4WP
 */

namespace GTM4WP\Tests\unit\Frontend;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use GTM4WP\Frontend\DefaultLanguage;
use GTM4WP\Tests\unit\TestCase;

/**
 * Covers the WPML/Polylang resolution shared by the master-language data layer
 * features (issue #145). Pure static helper, so it extends the base TestCase
 * (TC-3).
 *
 * A Brain Monkey stub of pll_* (here or in ANY other test file) defines the
 * function process-wide, so every case whose expectation is "Polylang is not
 * installed" runs in its own process (TS-16) - in-file ordering cannot protect
 * them under --order-by=random or from another file's Polylang cases.
 */
final class DefaultLanguageTest extends TestCase {

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_is_active_false_without_multilingual_plugin(): void {
		$this->assertFalse( DefaultLanguage::is_active() );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_ids_unchanged_without_multilingual_plugin(): void {
		$this->assertSame( 42, DefaultLanguage::post_id( 42, 'post' ) );
		$this->assertSame( 30, DefaultLanguage::term_id( 30, 'category' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_unavailable_reason_names_the_missing_plugins_when_nothing_can_resolve(): void {
		Functions\stubTranslationFunctions();

		$reason = DefaultLanguage::unavailable_reason( true );

		$this->assertStringContainsString( 'WPML or Polylang', $reason );
		// #361: a hedge, since a frontend-only filter is invisible in wp-admin.
		$this->assertStringContainsString( 'gtm4wp_master_language_post_id', $reason );
		$this->assertStringContainsString( 'gtm4wp_master_language_term_id', $reason );
		$this->assertStringNotContainsString( 'neither is active', $reason );
	}

	/**
	 * An option that resolves posts only is not told about the term filter
	 * (#366).
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_unavailable_reason_names_only_the_post_filter_for_a_post_only_option(): void {
		Functions\stubTranslationFunctions();

		$reason = DefaultLanguage::unavailable_reason( false );

		$this->assertStringContainsString( 'gtm4wp_master_language_post_id', $reason );
		$this->assertStringNotContainsString( 'gtm4wp_master_language_term_id', $reason );
	}

	public function test_unavailable_reason_is_empty_with_wpml(): void {
		Functions\stubTranslationFunctions();
		add_filter( 'wpml_current_language', static fn () => 'de' );

		$this->assertSame( '', DefaultLanguage::unavailable_reason( true ) );
		$this->assertSame( '', DefaultLanguage::unavailable_reason( false ) );
	}

	/**
	 * A third-party callback on a resolution filter the option reaches keeps it
	 * available: the filters are public API for other multilingual plugins.
	 *
	 * @param string $filter         The resolution filter a third party hooks.
	 * @param bool   $resolves_terms Whether the option resolves terms too.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'gtm4wp_master_language_post_id', true ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'gtm4wp_master_language_post_id', false ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'gtm4wp_master_language_term_id', true ) )]
	public function test_unavailable_reason_is_empty_with_a_resolution_filter_callback( string $filter, bool $resolves_terms ): void {
		Functions\stubTranslationFunctions();
		add_filter( $filter, static fn ( $resolved ) => $resolved );

		$this->assertSame( '', DefaultLanguage::unavailable_reason( $resolves_terms ) );
	}

	/**
	 * A term-filter callback cannot affect an option that resolves posts only,
	 * so its note stays (#366).
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_term_filter_callback_keeps_the_note_of_a_post_only_option(): void {
		Functions\stubTranslationFunctions();
		add_filter( 'gtm4wp_master_language_term_id', static fn ( $resolved ) => $resolved );

		$this->assertNotSame( '', DefaultLanguage::unavailable_reason( false ) );
	}

	public function test_non_positive_ids_are_returned_unchanged(): void {
		$this->assertSame( 0, DefaultLanguage::post_id( 0, 'post' ) );
		$this->assertSame( -5, DefaultLanguage::term_id( -5, 'category' ) );
	}

	public function test_wpml_resolves_post_and_term_ids_to_the_default_language(): void {
		$this->activate_wpml(
			array(
				42 => 8,
				30 => 3,
			)
		);

		$this->assertTrue( DefaultLanguage::is_active() );
		// Posts use the post type as the WPML element type, terms use the taxonomy.
		$this->assertSame( 8, DefaultLanguage::post_id( 42, 'post' ) );
		$this->assertSame( 3, DefaultLanguage::term_id( 30, 'category' ) );
	}

	public function test_wpml_untranslated_object_keeps_the_original_id(): void {
		// wpml_object_id's 4th `true` argument returns the original id when no
		// translation exists, so an untranslated object resolves to itself.
		$this->activate_wpml( array() );

		$this->assertSame( 42, DefaultLanguage::post_id( 42, 'post' ) );
		$this->assertSame( 30, DefaultLanguage::term_id( 30, 'category' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_post_id_is_filterable(): void {
		// With no plugin active a third party can still drive resolution through
		// the filter alone (e.g. to support another multilingual plugin).
		Filters\expectApplied( 'gtm4wp_master_language_post_id' )->zeroOrMoreTimes()->andReturnUsing(
			static fn ( $resolved, $id ) => 42 === (int) $id ? 99 : $resolved
		);

		$this->assertSame( 99, DefaultLanguage::post_id( 42, 'post' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_term_id_is_filterable(): void {
		Filters\expectApplied( 'gtm4wp_master_language_term_id' )->zeroOrMoreTimes()->andReturnUsing(
			static fn ( $resolved, $id ) => 30 === (int) $id ? 7 : $resolved
		);

		$this->assertSame( 7, DefaultLanguage::term_id( 30, 'category' ) );
	}

	public function test_wpml_null_resolution_keeps_the_original_id(): void {
		// Real WPML's wpml_object_id returns NULL for an element type it does
		// not know as translatable (a custom post type or taxonomy WPML is not
		// configured for) - despite the `true` original-fallback argument. The
		// numeric guard must keep the original id; without it the caller would
		// receive 0 and, e.g., a variation's item_group_id would become 0.
		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturn( null );

		$this->assertSame( 42, DefaultLanguage::post_id( 42, 'my_custom_type' ) );
		$this->assertSame( 30, DefaultLanguage::term_id( 30, 'my_custom_tax' ) );
	}

	public function test_wpml_without_a_default_language_skips_resolution(): void {
		// A broken/half-configured WPML answering the wpml_default_language
		// filter with null must short-circuit: wpml_object_id is never even
		// consulted and the ids pass through unchanged.
		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( null );
		Filters\expectApplied( 'wpml_object_id' )->never();

		$this->assertSame( 42, DefaultLanguage::post_id( 42, 'post' ) );
		$this->assertSame( 30, DefaultLanguage::term_id( 30, 'category' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_polylang_resolvers_without_pll_default_language_skip_resolution(): void {
		// Half-present Polylang (pll_get_post/pll_get_term defined,
		// pll_default_language not) - own process, because only there can the
		// function genuinely NOT exist (Brain Monkey stubs are process-sticky).
		Functions\when( 'pll_get_post' )->justReturn( 8 );
		Functions\when( 'pll_get_term' )->justReturn( 3 );

		$this->assertSame( 42, DefaultLanguage::post_id( 42, 'post' ) );
		$this->assertSame( 30, DefaultLanguage::term_id( 30, 'category' ) );
	}

	public function test_polylang_resolves_post_and_term_ids_to_the_default_language(): void {
		Functions\when( 'pll_default_language' )->justReturn( 'en' );
		Functions\when( 'pll_get_post' )->alias( static fn ( $id ): int => 42 === (int) $id ? 8 : 0 );
		Functions\when( 'pll_get_term' )->alias( static fn ( $id ): int => 30 === (int) $id ? 3 : 0 );

		$this->assertTrue( DefaultLanguage::is_active() );
		$this->assertSame( 8, DefaultLanguage::post_id( 42, 'post' ) );
		$this->assertSame( 3, DefaultLanguage::term_id( 30, 'category' ) );
	}

	public function test_polylang_untranslated_object_keeps_the_original_id(): void {
		// pll_get_post/pll_get_term return 0 when there is no translation.
		Functions\when( 'pll_default_language' )->justReturn( 'en' );
		Functions\when( 'pll_get_post' )->justReturn( 0 );
		Functions\when( 'pll_get_term' )->justReturn( 0 );

		$this->assertSame( 42, DefaultLanguage::post_id( 42, 'post' ) );
		$this->assertSame( 30, DefaultLanguage::term_id( 30, 'category' ) );
	}

	/**
	 * Activates WPML for a test: registers the wpml_current_language filter (so
	 * is_active() and the resolver detect WPML) and maps wpml_object_id /
	 * wpml_default_language.
	 *
	 * @param array<int, int> $map Current-language id => default-language id.
	 * @return void
	 */
	public function test_read_in_default_language_switches_wpml_for_the_read_and_back(): void {
		$lang = $this->model_wpml_language( 'es' );

		$seen = DefaultLanguage::read_in_default_language(
			static function () use ( $lang ) {
				return $lang->current;
			}
		);

		$this->assertSame( 'en', $seen, 'The read must run in the default language.' );
		$this->assertSame( 'es', $lang->current, 'The page language must be restored.' );
		$this->assertSame( array( 'en', 'es' ), $lang->switches );
	}

	public function test_read_in_default_language_restores_the_language_when_the_read_throws(): void {
		$lang = $this->model_wpml_language( 'es' );

		try {
			DefaultLanguage::read_in_default_language(
				static function () {
					throw new \RuntimeException( 'read failed' );
				}
			);
			$this->fail( 'The exception must reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'read failed', $e->getMessage() );
		}

		$this->assertSame( 'es', $lang->current );
	}

	public function test_read_in_default_language_does_not_switch_on_a_default_language_page(): void {
		$lang = $this->model_wpml_language( 'en' );

		$this->assertSame( 'value', DefaultLanguage::read_in_default_language( static fn () => 'value' ) );
		$this->assertSame( array(), $lang->switches );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_read_in_default_language_only_runs_the_read_without_wpml(): void {
		\Brain\Monkey\Actions\expectDone( 'wpml_switch_language' )->never();

		$this->assertSame( 7, DefaultLanguage::read_in_default_language( static fn () => 7 ) );
	}

	/**
	 * Models WPML's current language: the current/default filters and the
	 * wpml_switch_language action share one mutable state.
	 *
	 * @param string $current Language of the page.
	 * @return object{current: string, switches: string[]}
	 */
	private function model_wpml_language( string $current ): object {
		$lang = (object) array(
			'current'  => $current,
			'switches' => array(),
		);

		add_filter( 'wpml_current_language', static fn () => $lang->current );
		Filters\expectApplied( 'wpml_current_language' )->zeroOrMoreTimes()->andReturnUsing( static fn () => $lang->current );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		\Brain\Monkey\Actions\expectDone( 'wpml_switch_language' )->zeroOrMoreTimes()->whenHappen(
			static function ( $to ) use ( $lang ) {
				$lang->switches[] = $to;
				$lang->current    = $to;
			}
		);

		return $lang;
	}

	private function activate_wpml( array $map ): void {
		add_filter( 'wpml_current_language', static fn () => 'de' );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( 'en' );
		Filters\expectApplied( 'wpml_object_id' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $id ) use ( $map ) {
				return $map[ (int) $id ] ?? $id;
			}
		);
	}
}
