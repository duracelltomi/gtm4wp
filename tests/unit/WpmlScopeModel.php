<?php
/**
 * A test model of WPML's language scopes.
 *
 * @package GTM4WP
 */

namespace GTM4WP\Tests\unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;

/**
 * Models wpml_switch_language as WPML 5.0+ documents it: a language code opens
 * a scope on a stack, null closes the last open one, and with no open scope the
 * current language is the page's (RI-46, #701). A single mutable slot would hide
 * a restore that opens a second scope (UC-3).
 */
final class WpmlScopeModel {

	/**
	 * Open scopes, innermost last.
	 *
	 * @var string[]
	 */
	public array $stack = array();

	/**
	 * Every value the switch action received, null included.
	 *
	 * @var array<int, ?string>
	 */
	public array $switches = array();

	/**
	 * Sets up the model for one test.
	 *
	 * @param string $page_language    The language of the page.
	 * @param string $default_language The site's default language.
	 */
	public function __construct( private string $page_language, string $default_language = 'en' ) {
		$model = $this;

		add_filter( 'wpml_current_language', static fn () => $model->current() );
		Filters\expectApplied( 'wpml_current_language' )->zeroOrMoreTimes()->andReturnUsing( static fn () => $model->current() );
		Filters\expectApplied( 'wpml_default_language' )->zeroOrMoreTimes()->andReturn( $default_language );
		Actions\expectDone( 'wpml_switch_language' )->zeroOrMoreTimes()->whenHappen(
			static function ( $language = null ) use ( $model ) {
				$model->switches[] = $language;
				if ( null === $language ) {
					array_pop( $model->stack );
				} else {
					$model->stack[] = (string) $language;
				}
			}
		);
	}

	/**
	 * The current language: the innermost open scope, or the page's.
	 *
	 * @return string
	 */
	public function current(): string {
		return array() === $this->stack ? $this->page_language : (string) end( $this->stack );
	}
}
