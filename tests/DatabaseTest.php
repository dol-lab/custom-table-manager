<?php
declare(strict_types=1);

namespace DolLab\CustomTableManager\Tests;

require_once 'wpdb-mock.php'; // Provides functional \wpdb and \WP_Error mocks.

use PHPUnit\Framework\TestCase;
use DolLab\CustomTableManager\DatabaseTable;
use DolLab\CustomTableManager\TableConfigurationException;
use DolLab\CustomTableManager\TableOperationException;

class DatabaseTest extends TestCase {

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
	 * A minimal valid configuration array.
	 *
	 * @param array<string, mixed> $overrides Values to merge over the defaults.
	 * @return array<string, mixed>
	 */
	private function valid_config( array $overrides = array() ): array {
		return array_merge(
			array(
				'name'    => 'wp_things',
				'columns' => array(
					'id'   => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
					'name' => 'VARCHAR(255) NOT NULL',
				),
				'create' => 'CREATE TABLE {name} ( {columns_create} ) ENGINE=InnoDB',
			),
			$overrides
		);
	}

	private function make_table( array $overrides = array(), ?\wpdb $wpdb = null ): DatabaseTable {
		return new DatabaseTable( $this->valid_config( $overrides ), $wpdb ?? $this->wpdb, $this->logger );
	}

	// -------------------------------------------------------------------------
	// Constructor validation.
	// -------------------------------------------------------------------------

	public function test_constructor_builds_table_from_valid_config(): void {
		$table = $this->make_table();

		$this->assertSame( 'wp_things', $table->name );
		$this->assertSame( array( 'id', 'name' ), $table->get_columns() );
		$this->assertTrue( $table->allow_create );
	}

	public function test_constructor_throws_without_name(): void {
		$config = $this->valid_config();
		unset( $config['name'] );

		$this->expectException( TableConfigurationException::class );
		new DatabaseTable( $config, $this->wpdb, $this->logger );
	}

	public function test_constructor_throws_with_empty_name(): void {
		$this->expectException( TableConfigurationException::class );
		$this->make_table( array( 'name' => '' ) );
	}

	public function test_constructor_throws_without_columns(): void {
		$config = $this->valid_config();
		unset( $config['columns'] );

		$this->expectException( TableConfigurationException::class );
		new DatabaseTable( $config, $this->wpdb, $this->logger );
	}

	public function test_constructor_throws_without_create_key(): void {
		$config = $this->valid_config();
		unset( $config['create'] );

		$this->expectException( TableConfigurationException::class );
		new DatabaseTable( $config, $this->wpdb, $this->logger );
	}

	public function test_constructor_throws_on_invalid_create_value(): void {
		$this->expectException( TableConfigurationException::class );
		$this->make_table( array( 'create' => 123 ) );
	}

	public function test_constructor_allows_create_false(): void {
		$table = $this->make_table( array( 'create' => false ) );

		$this->assertFalse( $table->allow_create );
		$this->assertSame( '', $table->create_sql_template );
	}

	public function test_constructor_throws_on_unexpected_key(): void {
		$this->expectException( TableConfigurationException::class );
		$this->make_table( array( 'unexpected' => 'value' ) );
	}

	public function test_constructor_throws_when_updates_not_array(): void {
		$this->expectException( TableConfigurationException::class );
		$this->make_table( array( 'updates' => 'nope' ) );
	}

	public function test_constructor_accepts_sql_updates_without_warning(): void {
		$this->make_table(
			array(
				'updates' => array(
					'1.0.0' => 'create',
					'1.1.0' => 'ALTER TABLE {name} ADD x INT',
					'1.2.0' => array( 'ALTER TABLE {name} ADD y INT', 'ALTER TABLE {name} ADD z INT' ),
				),
			)
		);

		$warnings = array_filter( $this->logger->records, fn( $r ) => 'warning' === $r['level'] );
		$this->assertSame( array(), $warnings );
	}

	/**
	 * An invalid update fails at construction, not silently at run time.
	 */
	public function test_constructor_throws_on_unsupported_update_value(): void {
		$this->expectException( TableConfigurationException::class );
		$this->expectExceptionMessage( "version '1.1.0'" );
		$this->make_table( array( 'updates' => array( '1.1.0' => fn() => null ) ) );
	}

	/**
	 * An empty statement in a list is invalid too.
	 */
	public function test_constructor_throws_on_empty_statement_in_update_list(): void {
		$this->expectException( TableConfigurationException::class );
		$this->make_table( array( 'updates' => array( '1.1.0' => array( 'ALTER TABLE {name} ADD x INT', '' ) ) ) );
	}

	/**
	 * The table throws without logging: whoever catches it logs it once.
	 */
	public function test_constructor_logs_no_error_when_throwing(): void {
		try {
			$this->make_table( array( 'create' => 123 ) );
		} catch ( TableConfigurationException $e ) {
			$errors = array_filter( $this->logger->records, fn( $r ) => 'error' === $r['level'] );
			$this->assertSame( array(), $errors );
			return;
		}
		$this->fail( 'Expected a TableConfigurationException.' );
	}

	// -------------------------------------------------------------------------
	// Column helpers.
	// -------------------------------------------------------------------------

	public function test_has_column(): void {
		$table = $this->make_table();

		$this->assertTrue( $table->has_column( 'id' ) );
		$this->assertFalse( $table->has_column( 'missing' ) );
	}

	public function test_table_has_columns_returns_true_when_all_present(): void {
		$table = $this->make_table();

		$this->assertTrue( $table->table_has_columns( array( 'id', 'name' ) ) );
		$this->assertTrue( $table->table_has_columns( 'id' ) );
	}

	public function test_table_has_columns_returns_wp_error_for_missing(): void {
		$table  = $this->make_table();
		$result = $table->table_has_columns( array( 'id', 'missing' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertTrue( $result->has_errors() );
		$this->assertNotEmpty( $result->get_error_messages( 'column_not_found' ) );
	}

	// -------------------------------------------------------------------------
	// build_create_sql.
	// -------------------------------------------------------------------------

	public function test_build_create_sql_contains_expected_parts(): void {
		$table = $this->make_table();
		$sql   = $table->build_create_sql();

		$this->assertStringContainsString( '`wp_things`', $sql );
		$this->assertStringContainsString( '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', $sql );
		$this->assertStringContainsString( '`name` VARCHAR(255) NOT NULL', $sql );
		$this->assertStringContainsString( 'utf8mb4', $sql );
		$this->assertStringEndsWith( ';', $sql );
	}

	public function test_build_create_sql_strips_comments(): void {
		$table = $this->make_table(
			array(
				'create' => "CREATE TABLE {name} ( {columns_create} ) /* block comment */ -- line comment\n",
			)
		);
		$sql = $table->build_create_sql();

		$this->assertStringNotContainsString( 'block comment', $sql );
		$this->assertStringNotContainsString( 'line comment', $sql );
	}

	public function test_build_create_sql_throws_on_invalid_column_definition(): void {
		$table = $this->make_table(
			array(
				'columns' => array( 'id' => '' ),
			)
		);

		$this->expectException( TableOperationException::class );
		$table->build_create_sql();
	}

	// -------------------------------------------------------------------------
	// get_table_updates.
	// -------------------------------------------------------------------------

	public function test_get_table_updates_returns_due_versions_in_order(): void {
		$table = $this->make_table(
			array(
				'updates' => array(
					'1.2.0' => 'create',
					'1.0.0' => 'create',
					'1.1.0' => 'create',
				),
			)
		);

		$due = $table->get_table_updates( '1.0.0', '2.0.0' );

		$this->assertSame( array( '1.1.0', '1.2.0' ), $due );
	}

	public function test_get_table_updates_empty_when_up_to_date(): void {
		$table = $this->make_table(
			array(
				'updates' => array( '1.0.0' => 'create' ),
			)
		);

		$this->assertSame( array(), $table->get_table_updates( '2.0.0', '2.0.0' ) );
	}

	/**
	 * An update keyed above the new version waits until the version reaches it.
	 */
	public function test_get_table_updates_skips_versions_above_new_version(): void {
		$table = $this->make_table(
			array(
				'updates' => array(
					'1.1.0' => 'ALTER TABLE {name} ADD x INT',
					'1.3.0' => 'ALTER TABLE {name} ADD y INT',
				),
			)
		);

		$this->assertSame( array( '1.1.0' ), $table->get_table_updates( '1.0.0', '1.2.0' ) );
		$this->assertSame( array( '1.3.0' ), $table->get_table_updates( '1.2.0', '1.3.0' ) );
	}

	/**
	 * PHP turns the key '2' into int 2, which version_compare() rejects under strict_types.
	 */
	public function test_get_table_updates_returns_numeric_keys_as_strings(): void {
		$table = $this->make_table(
			array(
				'updates' => array(
					'2'   => 'ALTER TABLE {name} ADD x INT',
					'1.5' => 'ALTER TABLE {name} ADD y INT',
				),
			)
		);

		$this->assertSame( array( '1.5', '2' ), $table->get_table_updates( '1', '3' ) );
	}

	// -------------------------------------------------------------------------
	// create_table / drop_table.
	// -------------------------------------------------------------------------

	public function test_create_table_skipped_when_not_allowed(): void {
		$table = $this->make_table( array( 'create' => false ) );
		$table->create_table();

		$this->assertTrue( $this->logger->hasInfoThatContains( 'creation skipped' ) );
	}

	public function test_create_table_noop_when_table_exists(): void {
		// get_var returns the table name -> already exists.
		$wpdb = new class() extends \wpdb {
			public function get_var( $query = null ) {
				return 'wp_things';
			}
		};

		$table = $this->make_table( array(), $wpdb );
		$table->create_table();

		$this->assertTrue( $this->logger->hasInfoThatContains( 'already exists' ) );
	}

	public function test_create_table_creates_when_missing(): void {
		// Default mock: get_var() -> null (missing), query() -> true (success).
		$table = $this->make_table();
		$table->create_table();

		$this->assertTrue( $this->logger->hasInfoThatContains( 'created successfully' ) );
	}

	/**
	 * '_' in the table name is a LIKE wildcard: wp_things must not match wpXthings.
	 */
	public function test_create_table_escapes_like_wildcards(): void {
		$wpdb = new \RecordingWpdb();

		$this->make_table( array(), $wpdb )->create_table();

		$this->assertStringContainsString( "LIKE 'wp\\_things'", $wpdb->reads[0] );
	}

	public function test_create_table_throws_when_existence_check_errors(): void {
		// FailingWpdb: get_var() null (inherited) + last_error set -> failed check, not a missing table.
		$table = $this->make_table( array(), new \FailingWpdb() );

		$this->expectException( TableOperationException::class );
		$table->create_table();
	}

	public function test_create_table_throws_when_query_fails(): void {
		// FailingWpdb: get_var() null -> table missing, query() false -> CREATE fails.
		$table = $this->make_table( array(), new \FailingWpdb() );

		$this->expectException( TableOperationException::class );
		$table->create_table();
	}

	public function test_drop_table_success(): void {
		$table = $this->make_table();
		$table->drop_table();

		$this->assertTrue( $this->logger->hasInfoThatContains( 'dropped successfully' ) );
	}

	public function test_drop_table_skipped_without_create_template(): void {
		$table = $this->make_table( array( 'create' => false ) );
		$table->drop_table();

		$this->assertTrue( $this->logger->hasWarningThatContains( 'Skipping drop' ) );
	}

	public function test_drop_table_throws_when_query_fails(): void {
		$table = $this->make_table( array(), new \FailingWpdb() );

		$this->expectException( TableOperationException::class );
		$table->drop_table();
	}

	// -------------------------------------------------------------------------
	// execute_table_updates.
	// -------------------------------------------------------------------------

	public function test_execute_table_updates_runs_sql_with_name_replaced(): void {
		$wpdb = new \RecordingWpdb();

		$table = $this->make_table(
			array( 'updates' => array( '1.1.0' => 'ALTER TABLE {name} ADD COLUMN age INT' ) ),
			$wpdb
		);
		$table->execute_table_updates( array( '1.1.0' ) );

		$this->assertCount( 1, $wpdb->queries );
		$this->assertStringContainsString( '`wp_things`', $wpdb->queries[0] );
		$this->assertStringNotContainsString( '{name}', $wpdb->queries[0] );
	}

	public function test_execute_table_updates_handles_create_action(): void {
		// Default mock: get_var() -> null (missing), query() -> true (success).
		$table = $this->make_table( array( 'updates' => array( '1.1.0' => 'create' ) ) );
		$table->execute_table_updates( array( '1.1.0' ) );

		$this->assertTrue( $this->logger->hasInfoThatContains( 'created successfully' ) );
	}

	/**
	 * 'create' in a list runs in its place, and the other statements still run.
	 */
	public function test_execute_table_updates_runs_create_in_a_list_in_order(): void {
		$wpdb = new \RecordingWpdb();

		$table = $this->make_table(
			array(
				'updates' => array(
					'1.1.0' => array( 'create', 'INSERT INTO {name} (name) VALUES (1)' ),
				),
			),
			$wpdb
		);
		$table->execute_table_updates( array( '1.1.0' ) );

		$this->assertCount( 2, $wpdb->queries );
		$this->assertStringStartsWith( 'CREATE TABLE `wp_things`', $wpdb->queries[0] );
		$this->assertSame( 'INSERT INTO `wp_things` (name) VALUES (1)', $wpdb->queries[1] );
	}

	public function test_execute_table_updates_runs_multiple_statements(): void {
		$wpdb = new \RecordingWpdb();

		$table = $this->make_table(
			array(
				'updates' => array(
					'1.1.0' => array(
						'ALTER TABLE {name} ADD COLUMN a INT',
						'ALTER TABLE {name} ADD COLUMN b INT',
					),
				),
			),
			$wpdb
		);
		$table->execute_table_updates( array( '1.1.0' ) );

		$this->assertCount( 2, $wpdb->queries );
	}

	public function test_execute_table_updates_throws_on_query_failure(): void {
		$table = $this->make_table(
			array( 'updates' => array( '1.1.0' => 'ALTER TABLE {name} ADD x INT' ) ),
			new \FailingWpdb()
		);

		$this->expectException( TableOperationException::class );
		$table->execute_table_updates( array( '1.1.0' ) );
	}

	public function test_execute_table_updates_skips_missing_definition(): void {
		$table = $this->make_table( array( 'updates' => array( '1.1.0' => 'create' ) ) );
		// Ask for a version with no definition -> warning, no throw.
		$table->execute_table_updates( array( '9.9.9' ) );

		$this->assertTrue( $this->logger->hasWarningThatContains( 'Update definition missing' ) );
	}
}
