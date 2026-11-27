<?php
declare(strict_types=1);

namespace DolLab\CustomTableManager\Tests;

require_once 'wpdb-mock.php'; // Provides functional \wpdb and \WP_Error mocks.

use PHPUnit\Framework\TestCase;
use DolLab\CustomTableManager\SchemaManager;
use DolLab\CustomTableManager\DatabaseTable;
use DolLab\CustomTableManager\TableConfigurationException;
use DolLab\CustomTableManager\TableOperationException;

class SchemaManagerTest extends TestCase {

	/** @var \wpdb */
	protected $wpdb;

	/** @var TestLogger */
	protected $logger;

	public function setUp(): void {
		parent::setUp();
		$this->logger = new TestLogger();
		$this->wpdb   = new \wpdb();

		global $wpdb;
		$wpdb = $this->wpdb;
	}

	public function tearDown(): void {
		global $wpdb;
		unset( $wpdb );
		parent::tearDown();
	}

	/**
	 * @param string $name Table name.
	 * @return array<string, mixed>
	 */
	private function config( string $name ): array {
		return array(
			'name'    => $name,
			'columns' => array( 'id' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT' ),
			'create' => 'CREATE TABLE {name} ( {columns_create} )',
		);
	}

	private function make_manager( array $configs, ?\wpdb $wpdb = null ): SchemaManager {
		return new SchemaManager( $configs, $wpdb ?? $this->wpdb, $this->logger );
	}

	// -------------------------------------------------------------------------
	// Construction.
	// -------------------------------------------------------------------------

	public function test_constructor_loads_all_tables(): void {
		$manager = $this->make_manager(
			array( $this->config( 'wp_a' ), $this->config( 'wp_b' ) )
		);

		$this->assertCount( 2, $manager->get_all_tables() );
		$this->assertArrayHasKey( 'wp_a', $manager->get_all_tables() );
	}

	/**
	 * In its own process, so no other test has loaded a library class: the exception must
	 * autoload on its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constructor_throws_on_non_array_config(): void {
		$this->assertFalse( class_exists( DatabaseTable::class, false ) );
		$this->expectException( TableConfigurationException::class );
		$this->make_manager( array( 'not-an-array' ) );
	}

	public function test_constructor_wraps_invalid_table_config(): void {
		$this->expectException( TableConfigurationException::class );
		// Missing required 'columns' key -> DatabaseTable throws, SchemaManager re-wraps.
		$this->make_manager( array( array( 'name' => 'wp_bad', 'create' => 'CREATE TABLE {name} ()' ) ) );
	}

	public function test_constructor_warns_on_duplicate_table_names(): void {
		$manager = $this->make_manager(
			array( $this->config( 'wp_dup' ), $this->config( 'wp_dup' ) )
		);

		$this->assertCount( 1, $manager->get_all_tables() );
		$this->assertTrue( $this->logger->hasWarningThatContains( 'Duplicate table name' ) );
	}

	// -------------------------------------------------------------------------
	// get_table / accessors.
	// -------------------------------------------------------------------------

	public function test_get_table_returns_object(): void {
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ) );

		$this->assertInstanceOf( DatabaseTable::class, $manager->get_table( 'wp_a' ) );
	}

	public function test_get_table_throws_when_missing(): void {
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ) );

		$this->expectException( TableConfigurationException::class );
		$manager->get_table( 'wp_missing' );
	}

	public function test_get_logger_returns_injected_logger(): void {
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ) );

		// Injected loggers are used as-is (no decorator), so the same instance comes back.
		$this->assertSame( $this->logger, $manager->get_logger() );
	}

	public function test_add_logger_replaces_logger_including_tables(): void {
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ) );

		$new = new TestLogger();
		$manager->add_logger( $new );
		$manager->install(); // Emits records to the new logger.

		// Manager-level record.
		$this->assertTrue( $new->hasInfoThatContains( 'completed successfully for all tables' ) );
		// Table-level record: add_logger must propagate to the DatabaseTable objects too.
		$this->assertTrue( $new->hasInfoThatContains( 'created successfully' ) );
		$this->assertFalse( $this->logger->hasInfoThatContains( 'created successfully' ) );
	}

	// -------------------------------------------------------------------------
	// install.
	// -------------------------------------------------------------------------

	public function test_install_creates_all_tables(): void {
		$manager = $this->make_manager(
			array( $this->config( 'wp_a' ), $this->config( 'wp_b' ) )
		);
		$manager->install();

		$this->assertTrue( $this->logger->hasInfoThatContains( 'completed successfully for all tables' ) );
	}

	public function test_install_warns_when_no_tables(): void {
		$manager = $this->make_manager( array() );
		$manager->install();

		$this->assertTrue( $this->logger->hasWarningThatContains( 'No tables configured' ) );
	}

	public function test_install_throws_when_a_table_fails(): void {
		// FailingWpdb: get_var() null -> table missing, query() false -> CREATE fails.
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ), new \FailingWpdb() );

		$this->expectException( TableOperationException::class );
		$manager->install();
	}

	// -------------------------------------------------------------------------
	// uninstall.
	// -------------------------------------------------------------------------

	public function test_uninstall_drops_all_tables(): void {
		$manager = $this->make_manager(
			array( $this->config( 'wp_a' ), $this->config( 'wp_b' ) )
		);
		$manager->uninstall();

		$this->assertTrue( $this->logger->hasInfoThatContains( 'Uninstallation process completed successfully' ) );
	}

	public function test_uninstall_throws_when_a_table_fails(): void {
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ), new \FailingWpdb() );

		$this->expectException( TableOperationException::class );
		$manager->uninstall();
	}

	// -------------------------------------------------------------------------
	// update_table_version.
	// -------------------------------------------------------------------------

	public function test_update_skipped_when_version_not_newer(): void {
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ) );
		$manager->update_table_version( '2.0.0', '1.0.0' );

		$this->assertTrue( $this->logger->hasInfoThatContains( 'No update needed' ) );
	}

	public function test_update_warns_when_no_tables(): void {
		$manager = $this->make_manager( array() );
		$manager->update_table_version( '1.0.0', '2.0.0' );

		$this->assertTrue( $this->logger->hasWarningThatContains( 'Update skipped' ) );
	}

	public function test_update_no_applicable_updates_for_table(): void {
		// Table has no 'updates' defined -> nothing due, no error.
		$manager = $this->make_manager( array( $this->config( 'wp_a' ) ) );
		$manager->update_table_version( '1.0.0', '2.0.0' );

		$this->assertTrue( $this->logger->hasInfoThatContains( 'Update process completed successfully' ) );
	}

	public function test_update_applies_due_updates(): void {
		$wpdb = new \RecordingWpdb();

		$config              = $this->config( 'wp_a' );
		$config['updates']   = array( '1.5.0' => 'ALTER TABLE {name} ADD COLUMN x INT' );
		$manager             = $this->make_manager( array( $config ), $wpdb );
		$manager->update_table_version( '1.0.0', '2.0.0' );

		$this->assertNotEmpty( $wpdb->queries );
		$this->assertTrue( $this->logger->hasInfoThatContains( 'Successfully applied updates for table' ) );
	}

	/**
	 * The table throws, the manager logs it once and rethrows it.
	 */
	public function test_failed_update_is_logged_once(): void {
		$config            = $this->config( 'wp_a' );
		$config['updates'] = array( '1.5.0' => 'ALTER TABLE {name} ADD COLUMN x INT' );
		$manager           = $this->make_manager( array( $config ), new \FailingWpdb() );

		try {
			$manager->update_table_version( '1.0.0', '2.0.0' );
			$this->fail( 'Expected a TableOperationException.' );
		} catch ( TableOperationException $e ) {
			$this->assertStringContainsString( "version '1.5.0': boom", $e->getMessage() );
		}

		$errors = array_values( array_filter( $this->logger->records, fn( $r ) => 'error' === $r['level'] ) );
		$this->assertCount( 1, $errors );
		$this->assertSame( $e->getMessage(), $errors[0]['message'] );
	}
}
