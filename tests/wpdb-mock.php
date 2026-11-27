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

		public function esc_like( $text ) {
			return addcslashes( $text, '_%\\' );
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
 * wpdb mock that records every query() and get_var() call, reports success and a missing table.
 */
if ( ! class_exists( 'RecordingWpdb' ) ) {
	class RecordingWpdb extends wpdb {
		public $queries = array();

		/** @var string[] The queries get_var() saw. */
		public $reads = array();

		/**
		 * Record the query.
		 *
		 * @param string|null $query The query.
		 * @return null No row: the table is missing.
		 */
		public function get_var( $query = null ) {
			$this->reads[] = $query;
			return null;
		}

		public function query( $query ) {
			$this->queries[] = $query;
			return true;
		}
	}
}

/**
 * wpdb mock whose queries fail with a last_error set.
 * get_var() still returns null (inherited), so existence checks read as "check failed".
 */
if ( ! class_exists( 'FailingWpdb' ) ) {
	class FailingWpdb extends wpdb {
		public $last_error = 'boom';

		public function query( $query ) {
			return false;
		}
	}
}

/**
 * wpdb mock for UpdateLock: answers GET_LOCK with $lock_result and the version read with $stored,
 * and logs each step to $GLOBALS['ctm_wp']['events'] (see wp-functions-mock.php).
 */
if ( ! class_exists( 'LockingWpdb' ) ) {
	class LockingWpdb extends wpdb {
		public $dbname      = 'wordpress';
		public $base_prefix = 'wp_';
		public $sitemeta    = 'wp_sitemeta';
		public $options     = 'wp_options';

		/** @var string|null '1' got the lock, '0' timed out, null failed. */
		public $lock_result = '1';

		/** @var string|null The version in the database, null when there is none. */
		public $stored = null;

		/** @var string[] The lock name and read query seen last. */
		public $last = array();

		public function get_var( $query = null ) {
			if ( preg_match( "/GET_LOCK\( '([^']+)'/", $query, $m ) ) {
				$GLOBALS['ctm_wp']['events'][] = 'lock';
				$this->last['lock']            = $m[1];
				return $this->lock_result;
			}
			$GLOBALS['ctm_wp']['events'][] = 'read';
			$this->last['read']            = $query;
			return $this->stored;
		}

		public function query( $query ) {
			if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
				$GLOBALS['ctm_wp']['events'][] = 'release';
			}
			return 1;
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
