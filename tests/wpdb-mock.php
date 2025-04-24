<?php
/**
 * Basic mock for the WordPress $wpdb class for testing purposes.
 */
if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public $prefix     = 'wp_';
		public $last_error = '';

		public function prepare( $query, ...$args ) {
			// Basic placeholder replacement for testing.
			foreach ( $args as $arg ) {
				if ( is_int( $arg ) ) {
					$query = preg_replace( '/%d/', (string) $arg, $query, 1 );
				} elseif ( is_float( $arg ) ) {
					$query = preg_replace( '/%f/', (string) $arg, $query, 1 );
				} else { // Assume string %s.
					$query = preg_replace( '/%s/', "'" . $this->_escape( (string) $arg ) . "'", $query, 1 );
				}
			}
			$query = str_replace( '%%', '%', $query ); // Handle escaped %.
			return $query;
		}

		public function query( $query ) {
			// Default behavior: return true (success).
			// This will be overridden by specific test expectations.
			return true;
		}

		public function get_var( $query = null ) {
			// Default behavior: return null.
			// This will be overridden by specific test expectations.
			return null;
		}

		public function _escape( $data ) {
			// Basic escape simulation.
			return str_replace( "'", "''", $data );
		}

		public function get_charset_collate() {
			return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
		}

		public function suppress_errors( $suppress = true ) {
			// Mock method, does nothing functionally here.
			return true; // Return previous state (always true for mock).
		}
	}
}

/**
 * Basic mock for the WordPress WP_Error class for testing purposes.
 */
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $errors     = array();
		private $error_data = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( ! empty( $code ) ) {
				$this->add( $code, $message, $data );
			}
		}

		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			if ( ! empty( $data ) ) {
				$this->add_data( $data, $code ); // Use add_data internally for consistency
			}
		}

		/**
		 * Add data to an error code.
		 *
		 * @param mixed  $data Error data.
		 * @param string $code Error code.
		 */
		public function add_data( $data, $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			$this->error_data[ $code ] = $data;
		}

		public function get_error_codes() {
			return array_keys( $this->errors );
		}

		public function get_error_code() {
			$codes = $this->get_error_codes();
			return $codes[0] ?? '';
		}

		public function get_error_messages( $code = '' ) {
			if ( empty( $code ) ) {
				$all_messages = array();
				foreach ( $this->errors as $code_errors ) {
					$all_messages = array_merge( $all_messages, $code_errors );
				}
				return $all_messages;
			}
			return $this->errors[ $code ] ?? array();
		}

		public function get_error_message( $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			$messages = $this->get_error_messages( $code );
			return $messages[0] ?? '';
		}

		public function get_error_data( $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			return $this->error_data[ $code ] ?? null;
		}

		public function has_errors() {
			return ! empty( $this->errors );
		}
	}
}
