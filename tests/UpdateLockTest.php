<?php
/**
 * Tests for UpdateLock.
 *
 * @package DolLab\CustomTableManager
 */

declare(strict_types=1);

namespace DolLab\CustomTableManager\Tests;

require_once 'wpdb-mock.php';
require_once 'wp-functions-mock.php';

use PHPUnit\Framework\TestCase;
use DolLab\CustomTableManager\UpdateLock;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- test names say what they test.

/**
 * UpdateLock::run_once() against a scripted wpdb and option cache.
 */
class UpdateLockTest extends TestCase {

	/**
	 * The scripted database.
	 *
	 * @var \LockingWpdb
	 */
	private $wpdb;

	/**
	 * Records the warnings.
	 *
	 * @var TestLogger
	 */
	private $logger;

	/**
	 * What $update was called with.
	 *
	 * @var array<int, string|false>
	 */
	private $calls;

	public function setUp(): void {
		parent::setUp();
		$this->wpdb   = new \LockingWpdb();
		$this->logger = new TestLogger();
		$this->calls  = array();

		$GLOBALS['ctm_wp'] = array(
			'site_options' => array(),
			'multisite'    => true,
			'events'       => array(),
		);
	}

	/**
	 * Set the version in the option cache and in the database.
	 *
	 * @param string|null $cached Version this request read at start, null for none.
	 * @param string|null $stored Version in the database now, null for none.
	 */
	private function versions( ?string $cached, ?string $stored ): void {
		if ( null !== $cached ) {
			$GLOBALS['ctm_wp']['site_options']['plugin_db_version'] = $cached;
		}
		$this->wpdb->stored = $stored;
	}

	/**
	 * Run the update to 1.1 with an $update that records its call and returns $result.
	 *
	 * @param bool $result What $update returns.
	 * @return bool What run_once() returned.
	 */
	private function run_update( bool $result = true ): bool {
		return UpdateLock::run_once(
			$this->wpdb,
			'plugin_db_version',
			'1.1',
			function ( $installed ) use ( $result ) {
				$this->calls[]                 = $installed;
				$GLOBALS['ctm_wp']['events'][] = 'update';
				return $result;
			},
			$this->logger
		);
	}

	/**
	 * What happened, in order.
	 *
	 * @return array<int, string>
	 */
	private function events(): array {
		return $GLOBALS['ctm_wp']['events'];
	}

	/**
	 * The version in the option cache.
	 *
	 * @return string|false
	 */
	private function stored_version() {
		return $GLOBALS['ctm_wp']['site_options']['plugin_db_version'] ?? false;
	}

	public function test_up_to_date_takes_no_lock(): void {
		$this->versions( '1.1', '1.1' );

		$this->assertFalse( $this->run_update() );
		$this->assertSame( array(), $this->events() );
	}

	public function test_newer_installed_version_takes_no_lock(): void {
		$this->versions( '2.0', '2.0' );

		$this->assertFalse( $this->run_update() );
		$this->assertSame( array(), $this->events() );
	}

	public function test_behind_updates_and_stores_the_version_under_the_lock(): void {
		$this->versions( '1.0', '1.0' );

		$this->assertTrue( $this->run_update() );
		$this->assertSame( array( 'lock', 'read', 'update', 'store', 'release' ), $this->events() );
		$this->assertSame( array( '1.0' ), $this->calls );
		$this->assertSame( '1.1', $this->stored_version() );
	}

	public function test_missing_version_reaches_update_as_false(): void {
		$this->versions( null, null );

		$this->assertTrue( $this->run_update() );
		$this->assertSame( array( false ), $this->calls );
	}

	public function test_update_gets_the_version_read_past_the_cache(): void {
		$this->versions( '0.9', '1.0' );

		$this->run_update();
		$this->assertSame( array( '1.0' ), $this->calls );
	}

	public function test_skips_an_update_another_request_finished_while_it_waited(): void {
		$this->versions( '1.0', '1.1' );

		$this->assertFalse( $this->run_update() );
		$this->assertSame( array( 'lock', 'read', 'release' ), $this->events() );
	}

	public function test_failed_update_keeps_the_version(): void {
		$this->versions( '1.0', '1.0' );

		$this->assertFalse( $this->run_update( false ) );
		$this->assertSame( array( 'lock', 'read', 'update', 'release' ), $this->events() );
		$this->assertSame( '1.0', $this->stored_version() );
	}

	public function test_throwing_update_releases_the_lock(): void {
		$this->versions( '1.0', '1.0' );

		try {
			UpdateLock::run_once(
				$this->wpdb,
				'plugin_db_version',
				'1.1',
				static function () {
					throw new \RuntimeException( 'migration failed' );
				}
			);
			$this->fail( 'The exception did not propagate.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'migration failed', $e->getMessage() );
		}
		$this->assertSame( array( 'lock', 'read', 'release' ), $this->events() );
		$this->assertSame( '1.0', $this->stored_version() );
	}

	public function test_lock_timeout_answers_503_without_updating(): void {
		$this->versions( '1.0', '1.0' );
		$this->wpdb->lock_result = '0';

		try {
			$this->run_update();
			$this->fail( 'wp_die() was not called.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 503, $e->getCode() );
		}
		$this->assertSame( array( 'lock' ), $this->events() );
		$this->assertTrue( $this->logger->hasWarningThatContains( 'Answering 503' ) );
	}

	public function test_single_site_reads_the_options_table(): void {
		$GLOBALS['ctm_wp']['multisite'] = false;
		$this->versions( '1.0', '1.0' );

		$this->run_update();
		$this->assertStringContainsString( 'FROM wp_options', $this->wpdb->last['read'] );
	}

	public function test_lock_is_per_database_prefix_and_option(): void {
		$this->versions( '1.0', '1.0' );
		$this->run_update();
		$first = $this->wpdb->last['lock'];

		$this->versions( '1.0', '1.0' );
		$this->wpdb->base_prefix = 'other_';
		$this->run_update();

		$this->assertNotSame( $first, $this->wpdb->last['lock'] );
		$this->assertLessThanOrEqual( 64, strlen( $first ), 'MySQL lock names are at most 64 characters.' );
	}
}
