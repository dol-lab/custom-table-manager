<?php
declare(strict_types=1);

namespace DolLab\CustomTableManager\Tests;

require_once 'wpdb-mock.php'; // Include wpdb mock if needed.

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Exception;
use wpdb; // Import wpdb if needed


class DatabaseTest extends TestCase {

	/** @var \wpdb|\PHPUnit\Framework\MockObject\MockObject */
	protected $wpdb_mock; // PHPUnit mock object.
	protected $logger;

	public function setUp(): void {
		parent::setUp();

		$this->logger = new NullLogger(); // Use NullLogger for tests.

		// Use PHPUnit getMockBuilder to mock methods on our defined wpdb class.
		$this->wpdb_mock = $this->getMockBuilder( \wpdb::class ) // Use wpdb::class.
			->addMethods( array( 'prepare', 'query', 'get_var', '_escape', 'get_charset_collate', 'suppress_errors' ) ) // Keep addMethods if needed, or remove if base class has them
			->getMock();

		// Define behavior for the mocked methods
		$this->wpdb_mock->method( 'prepare' )->willReturnCallback(
			function ( $query, ...$args ) {
				// Very basic placeholder replacement for testing purposes
				foreach ( $args as $arg ) {
					if ( is_int( $arg ) ) {
						$query = preg_replace( '/%d/', (string) $arg, $query, 1 );
					} elseif ( is_float( $arg ) ) {
						 $query = preg_replace( '/%f/', (string) $arg, $query, 1 );
					} else { // Assume string %s
						$query = preg_replace( '/%s/', (string) $arg, $query, 1 );
					}
				}
				$query = str_replace( '%%', '%', $query ); // Handle escaped %.
				return $query;
			}
		);
		$this->wpdb_mock->method( 'get_var' )->willReturn( null ); // Default null.
		$this->wpdb_mock->method( 'query' )->willReturn( true );   // Default success
		$this->wpdb_mock->method( '_escape' )->willReturnCallback( fn( $c)=>$c );   // Default success.
		$this->wpdb_mock->method( 'get_charset_collate' )->willReturn( 'uft8mb4' );   // Default success.
		$this->wpdb_mock->method( 'suppress_errors' )->willReturn( true );   // Default success.

		// Add the prefix property directly to the mock object if not handled by base class mock
		// If getMockBuilder(wpdb::class) works, this might not be needed if prefix is public in base
		$this->wpdb_mock->prefix = 'wp_';

		// Assign the mock object to the global variable.
		global $wpdb;
		$wpdb = $this->wpdb_mock;
	}

	public function tearDown(): void {
		global $wpdb;
		unset( $wpdb ); // Unset the global variable.
		parent::tearDown();
	}
}
