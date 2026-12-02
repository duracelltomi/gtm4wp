<?php
/**
 * Minimal WordPress class stubs for unit testing.
 *
 * @package GTM4WP
 */

// phpcs:disable

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = '' ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_Term' ) ) {
	class WP_Term {
		public $term_id;
		public $slug;
		public $name;

		public function __construct( array $fields = array() ) {
			foreach ( $fields as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	// Loaded for every test, not only the EDD ones, so an instanceof check
	// cannot pass or fail on test order (TS-16).
	class WP_Post {
		public $ID           = 0;
		public $post_title   = '';
		public $post_content = '';

		public function __construct( array $fields = array() ) {
			foreach ( $fields as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_Block' ) ) {
	// Core's constructor shape; only the resolved context is modelled.
	class WP_Block {
		public $parsed_block = array();
		public $context      = array();

		public function __construct( $block, $available_context = array(), $registry = null ) {
			$this->parsed_block = $block;
			$this->context      = $available_context;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		private array $headers = array();

		public function __construct( private $data = null, private int $status = 200 ) {}

		public function get_data() {
			return $this->data;
		}

		public function get_status(): int {
			return $this->status;
		}

		public function header( $key, $value, $replace = true ) {
			$this->headers[ $key ] = $value;
		}

		public function get_headers(): array {
			return $this->headers;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		public function __construct( private array $params = array(), private array $headers = array() ) {}

		public function get_param( string $key ) {
			return $this->params[ $key ] ?? null;
		}

		public function get_header( string $key ) {
			// WordPress normalizes header names (case-insensitive, '-'/'_' equivalent).
			$normalized = strtolower( str_replace( '-', '_', $key ) );
			foreach ( $this->headers as $name => $value ) {
				if ( strtolower( str_replace( '-', '_', (string) $name ) ) === $normalized ) {
					return $value;
				}
			}
			return null;
		}

		/**
		 * The route this request was matched to, e.g. /gtm4wp/v2/visitor-data. Real
		 * requests carry it; code that scopes a rest_pre_serve_request filter to its
		 * own namespace reads it.
		 *
		 * @var string
		 */
		private string $route = '';

		public function set_route( string $route ): void {
			$this->route = $route;
		}

		public function get_route(): string {
			return $this->route;
		}

		/**
		 * The GET parameters, which core's JSONP handling reads `_jsonp` from.
		 *
		 * @var array
		 */
		private array $query_params = array();

		public function set_query_params( array $params ): void {
			$this->query_params = $params;
		}

		public function get_query_params(): array {
			return $this->query_params;
		}
	}
}

// phpcs:enable
