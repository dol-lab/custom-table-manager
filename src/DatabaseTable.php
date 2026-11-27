<?php
/**
 * Database Table Definition Class
 *
 * Represents a single database table and its management operations.
 *
 * @package DolLab\CustomTableManager
 */

declare(strict_types=1);

namespace DolLab\CustomTableManager;

use Throwable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Represents a database table configuration and provides methods
 * for creation, deletion, and updates.
 *
 * Failures are thrown, not logged here: SchemaManager logs each one once, and a caller of this
 * class logs what it catches.
 */
class DatabaseTable {

	/**
	 * The name of the table (including WordPress prefix).
	 *
	 * @var string
	 */
	public string $name;

	/**
	 * Column definitions.
	 * Format: ['column_name' => 'SQL definition']
	 *
	 * @var array<string, string>
	 */
	public array $columns;

	/**
	 * The base CREATE TABLE statement template.
	 * Placeholders: {name}, {columns_create}
	 *
	 * @var string
	 */
	public string $create_sql_template = '';

	/**
	 * Update definitions.
	 *
	 * @var array<string|array<string>>
	 */
	public array $updates = array();

	/**
	 * Whether the table should be automatically created.
	 *
	 * @var bool
	 */
	public bool $allow_create = true;

	/**
	 * MySQL/MariaDB error numbers meaning "the schema is already in the state this
	 * statement wanted to reach".
	 *
	 * An update run can be retried: a previous run may have died after applying some of a
	 * version's statements but before the caller recorded the version as installed (a fatal
	 * mid-run, or two requests racing into the same update). Re-running then hits these
	 * errors on the already-applied statements. Treating them as failures makes the retry
	 * fail forever, so the version can never be recorded and every subsequent request
	 * retries and fails again.
	 *
	 * Only errors that are safe by *name* belong here: the object exists, or is already
	 * gone. Anything describing a mismatch (wrong type, missing table) must still fail.
	 *
	 * @var array<int, string>
	 */
	public array $benign_update_errnos = array(
		1050 => 'table already exists',
		1060 => 'duplicate column name',
		1061 => 'duplicate key name',
		1091 => "can't DROP; column/key does not exist",
		1826 => 'duplicate foreign key constraint name',
	);

	/**
	 * Logger instance.
	 *
	 * @var LoggerInterface
	 */
	private LoggerInterface $logger;

	/**
	 * WordPress database abstraction object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Default expected keys in the configuration array.
	 *
	 * @var string[]
	 */
	private static array $default_keys = array(
		'name',
		'columns',
		'create',  // False or a CREATE TABLE template.
		'updates', // Version => 'create', an SQL string, or a list of these.
	);

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $config Table configuration array.
	 * @param \wpdb                $wpdb   WordPress database abstraction object.
	 * @param LoggerInterface|null $logger Optional PSR-3 logger instance. Defaults to NullLogger.
	 * @throws TableConfigurationException If required configuration keys are missing, have invalid types, or unexpected keys are present.
	 */
	public function __construct( array $config, \wpdb $wpdb, ?LoggerInterface $logger = null ) {
		$this->logger = $logger ?? new NullLogger();
		$this->wpdb   = $wpdb;

		if ( empty( $config['name'] ) || ! is_string( $config['name'] ) ) {
			throw new TableConfigurationException( 'DatabaseTable config requires a non-empty string "name".' );
		}
		$name = $config['name'];

		if ( ! isset( $config['columns'] ) || ! is_array( $config['columns'] ) ) {
			throw new TableConfigurationException( "Table '$name': config requires an array \"columns\"." );
		}

		$create = $config['create'] ?? null;
		if ( false !== $create && ( ! is_string( $create ) || '' === $create ) ) {
			throw new TableConfigurationException( "Table '$name': \"create\" must be false or a non-empty SQL string, got " . gettype( $create ) . '.' );
		}

		$unexpected = array_diff( array_keys( $config ), self::$default_keys );
		if ( $unexpected ) {
			throw new TableConfigurationException( "Table '$name': unexpected config key '" . implode( "', '", $unexpected ) . "'. Allowed keys: " . implode( ', ', self::$default_keys ) . '.' );
		}

		$updates = $config['updates'] ?? array();
		if ( ! is_array( $updates ) ) {
			throw new TableConfigurationException( "Table '$name': \"updates\" must be an array, got " . gettype( $updates ) . '.' );
		}
		foreach ( $updates as $version => $update ) {
			if ( ! self::is_valid_update( $update ) ) {
				throw new TableConfigurationException( "Table '$name': the update for version '$version' must be 'create', a non-empty SQL string, or a list of these." );
			}
		}

		$this->name                = $name;
		$this->columns             = $config['columns'];
		$this->allow_create        = false !== $create;
		$this->create_sql_template = $this->allow_create ? $create : '';
		$this->updates             = $updates;

		$this->logger->debug(
			'DatabaseTable initialized.',
			array(
				'table'        => $this->name,
				'allow_create' => $this->allow_create,
			)
		);
	}

	/**
	 * Sets or replaces the logger instance used by this table.
	 *
	 * @param LoggerInterface $logger The PSR-3 logger instance to use.
	 * @return void
	 */
	public function set_logger( LoggerInterface $logger ): void {
		$this->logger = $logger;
	}

	/**
	 * Whether an 'updates' value is one execute_table_updates() can run: the 'create' keyword,
	 * a non-empty SQL string, or an array of such strings (Closures are not supported).
	 *
	 * @param mixed $update The configured update value.
	 * @return bool
	 */
	private static function is_valid_update( $update ): bool {
		if ( is_string( $update ) && '' !== $update ) {
			return true;
		}
		if ( is_array( $update ) && ! empty( $update ) ) {
			foreach ( $update as $statement ) {
				if ( ! is_string( $statement ) || '' === $statement ) {
					return false;
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * Get the names of the columns defined for this table.
	 *
	 * @return string[] List of column names.
	 */
	public function get_columns(): array {
		return array_keys( $this->columns );
	}

	/**
	 * Check if a specific column name is defined for this table.
	 *
	 * @param string $column_name The column name to check.
	 * @return bool True if the column exists, false otherwise.
	 */
	public function has_column( string $column_name ): bool {
		return array_key_exists( $column_name, $this->columns );
	}

	/**
	 * Builds the full CREATE TABLE SQL statement from the template and column definitions.
	 *
	 * @return string The complete CREATE TABLE SQL statement.
	 * @throws TableOperationException If the template is invalid or column definitions are missing/invalid.
	 */
	public function build_create_sql(): string {
		if ( '' === $this->create_sql_template ) {
			throw new TableOperationException( "Invalid or empty 'create' SQL template provided for table '{$this->name}'." );
		}
		if ( empty( $this->columns ) ) {
			throw new TableOperationException( "Cannot build CREATE SQL for table '{$this->name}' without column definitions." );
		}

		$this->logger->debug( 'Building CREATE SQL.', array( 'table' => $this->name ) );

		$sql_template = preg_replace( '/\/\*.*?\*\//s', '', $this->create_sql_template );
		$sql_template = trim( preg_replace( '/--.*$/m', '', $sql_template ) );

		$columns_create_sql = '';
		foreach ( $this->columns as $name => $definition ) {
			if ( ! is_string( $definition ) || '' === $definition ) {
				throw new TableOperationException( "Invalid definition for column '$name' in table '{$this->name}'." );
			}
			$columns_create_sql .= "\t" . '`' . $this->wpdb->_escape( $name ) . '` ' . $definition . ",\n";
		}
		$columns_create_sql = rtrim( trim( $columns_create_sql ), ',' );

		$replacements = array(
			'{name}'           => $this->quoted_name(),
			'{columns_create}' => $columns_create_sql,
		);

		$sql = str_ireplace( array_keys( $replacements ), array_values( $replacements ), $sql_template );

		$charset_collate = $this->wpdb->get_charset_collate();
		$sql             = trim( $sql ) . ' ' . $charset_collate . ';';

		$this->logger->debug(
			'CREATE SQL built successfully.',
			array(
				'table'       => $this->name,
				'sql_preview' => substr( $sql, 0, 100 ) . '...',
			)
		);
		return $sql;
	}

	/**
	 * Creates the database table if it doesn't exist.
	 *
	 * @return void
	 * @throws TableOperationException If checking table existence fails, building SQL fails, or the CREATE query fails.
	 */
	public function create_table(): void {

		$context = array( 'table' => $this->name );
		$this->logger->info( 'Attempting to create table.', $context );

		if ( ! $this->allow_create ) {
			$this->logger->info( 'Table creation skipped based on configuration (\'create\' => false).', $context );
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- False positive with SHOW TABLES LIKE. It is prepared.
		$table_exists = $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $this->name ) ) );

		if ( $this->name === $table_exists ) {
			$this->logger->info( 'Table already exists.', $context );
			return;
		}
		if ( null === $table_exists && $this->wpdb->last_error ) {
			throw new TableOperationException( "Error checking if table '{$this->name}' exists: {$this->wpdb->last_error}" );
		}

		if ( ! $this->query( $this->build_create_sql() ) ) {
			throw new TableOperationException( "Failed to execute CREATE statement for table '{$this->name}'. Error: {$this->wpdb->last_error}" );
		}
		$this->logger->info( "Table '{$this->name}' created successfully.", $context );
	}

	/**
	 * Drops the database table if it exists.
	 *
	 * @return void
	 * @throws TableOperationException If the DROP query fails.
	 */
	public function drop_table(): void {

		$context = array( 'table' => $this->name );
		$this->logger->info( 'Attempting to drop table.', $context );

		if ( empty( $this->create_sql_template ) ) {
			$this->logger->warning( "Skipping drop for table '{$this->name}': Table lacks a 'create' definition in config.", $context );
			return;
		}

		if ( ! $this->query( 'DROP TABLE IF EXISTS ' . $this->quoted_name() . ';' ) ) {
			throw new TableOperationException( "Failed to execute DROP statement for table '{$this->name}'. Error: {$this->wpdb->last_error}" );
		}
		$this->logger->info( "Table '{$this->name}' dropped successfully (or did not exist).", $context );
	}

	/**
	 * The versions in 'updates' above $old_version and up to $new_version, ascending.
	 *
	 * An update keyed above $new_version is not due yet: it runs once the version reaches it, and
	 * running it now would run it twice.
	 *
	 * @param string $old_version The currently installed version string.
	 * @param string $new_version The version being installed.
	 * @return string[] Version strings, sorted chronologically.
	 */
	public function get_table_updates( string $old_version, string $new_version ): array {
		$updates_due = array();

		foreach ( array_keys( $this->updates ) as $update_version ) {
			$update_version = (string) $update_version; // PHP turns a key like '2' into int 2.
			if ( version_compare( $old_version, $update_version, '<' ) && version_compare( $update_version, $new_version, '<=' ) ) {
				$updates_due[] = $update_version;
			}
		}
		usort( $updates_due, 'version_compare' );
		return $updates_due;
	}

	/**
	 * Executes the table updates of the given versions, each version's statements in order.
	 *
	 * @param string[] $version_numbers Version strings whose updates to apply, as returned by get_table_updates().
	 * @return void
	 * @throws TableOperationException If a statement fails with an error that is not benign.
	 */
	public function execute_table_updates( array $version_numbers ): void {
		foreach ( $version_numbers as $version_number ) {
			$version_context = array(
				'table'          => $this->name,
				'update_version' => $version_number,
			);

			if ( ! isset( $this->updates[ $version_number ] ) ) {
				$this->logger->warning( "Update definition missing for table '{$this->name}', version '{$version_number}'. Skipping.", $version_context );
				continue;
			}
			$this->logger->info( "Applying update for table '{$this->name}', version '{$version_number}'.", $version_context );

			foreach ( (array) $this->updates[ $version_number ] as $index => $statement ) {
				if ( 'create' === $statement ) {
					$this->create_table();
					continue;
				}

				$sql           = str_ireplace( '{name}', $this->quoted_name(), $statement );
				$query_context = $version_context + array(
					'sql_index'   => $index,
					'sql_preview' => substr( $sql, 0, 100 ) . '...',
				);
				$this->logger->debug( 'Executing update query.', $query_context );

				if ( $this->query( $sql ) ) {
					continue;
				}

				$last_error = $this->wpdb->last_error ? $this->wpdb->last_error : 'Unknown query error.';
				$benign     = $this->benign_update_error( $this->last_errno(), $last_error );
				if ( null === $benign ) {
					throw new TableOperationException( "Error executing update query for table '{$this->name}', version '{$version_number}': {$last_error}" );
				}
				// Already applied by an earlier (partial or concurrent) run: the schema is in the state
				// this statement wanted, so keep going.
				$this->logger->info( "Skipping already-applied update query for table '{$this->name}', version '{$version_number}': {$benign}.", $query_context );
			}

			$this->logger->info( "Successfully applied update for table '{$this->name}', version '{$version_number}'.", $version_context );
		}
	}

	/**
	 * The table name as a quoted identifier.
	 *
	 * @return string
	 */
	private function quoted_name(): string {
		return '`' . $this->wpdb->_escape( $this->name ) . '`';
	}

	/**
	 * Run a schema statement with wpdb's error output off.
	 *
	 * On failure, read last_errno() before anything else queries the database.
	 *
	 * @param string $sql The statement.
	 * @return bool Whether it succeeded.
	 * @throws TableOperationException If the driver throws (mysqli in strict report mode).
	 */
	private function query( string $sql ): bool {
		$suppressed = $this->wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL from the table config; it cannot be prepared.
			return false !== $this->wpdb->query( $sql );
		} catch ( Throwable $e ) {
			throw new TableOperationException( "Query on table '{$this->name}' threw: " . $e->getMessage(), 0, $e );
		} finally {
			$this->wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * The driver error number of the most recent query, or 0 if it cannot be determined.
	 *
	 * Wpdb keeps $dbh protected but proxies reads through __get(), so the mysqli handle is
	 * reachable. Test doubles and non-mysqli setups have no handle; they get 0 and fall back
	 * to message matching.
	 *
	 * @return int
	 */
	private function last_errno(): int {
		$dbh = isset( $this->wpdb->dbh ) ? $this->wpdb->dbh : null;

		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- Reading the driver errno; wpdb exposes no accessor for it.
		return $dbh instanceof \mysqli ? (int) \mysqli_errno( $dbh ) : 0;
	}

	/**
	 * Decide whether a failed update statement merely re-applied something already in place.
	 *
	 * Matches on the driver errno when available. The message fallback exists for setups where
	 * the handle is unreachable; it is matched case-insensitively against the English server
	 * messages, so a server running localised messages simply reports the error as fatal
	 * rather than silently mis-classifying it.
	 *
	 * @param int    $errno      Driver error number, 0 if unknown.
	 * @param string $last_error Error message reported by wpdb.
	 * @return string|null Human-readable reason if benign, null if the error is fatal.
	 */
	private function benign_update_error( int $errno, string $last_error ): ?string {
		if ( isset( $this->benign_update_errnos[ $errno ] ) ) {
			return $this->benign_update_errnos[ $errno ];
		}

		if ( 0 !== $errno ) {
			return null; // Errno known and not in the allowlist: a real failure.
		}

		$patterns = array(
			1050 => '/already exists/i',
			1060 => '/duplicate column name/i',
			1061 => '/duplicate key name/i',
			1091 => "/can't drop/i",
			1826 => '/duplicate foreign key constraint name/i',
		);

		foreach ( $patterns as $code => $pattern ) {
			if ( isset( $this->benign_update_errnos[ $code ] ) && preg_match( $pattern, $last_error ) ) {
				return $this->benign_update_errnos[ $code ];
			}
		}

		return null;
	}

	/**
	 * Check if the specified column names exist in this table definition.
	 *
	 * @param string|string[] $column_names Column name(s) to check. Can be a single string or an array of strings.
	 * @return true|\WP_Error Returns true if all columns exist, otherwise a WP_Error object containing messages for missing columns.
	 */
	public function table_has_columns( $column_names ) {
		$errors = new \WP_Error();

		if ( ! empty( $column_names ) ) {
			if ( is_string( $column_names ) ) {
				$column_names = array( $column_names );
			}

			foreach ( $column_names as $column ) {
				if ( ! is_string( $column ) || empty( $column ) ) {
					$errors->add( 'invalid_column_name', 'Invalid column name provided for checking.' );
					continue;
				}

				if ( ! $this->has_column( $column ) ) {
					$defined_columns = implode( ', ', $this->get_columns() );
					$error_message   = sprintf(
						'Column "%1$s" not found in table "%2$s". Defined columns: %3$s',
						$column,
						$this->name,
						$defined_columns
					);
					$errors->add(
						'column_not_found',
						$error_message,
						array(
							'column'   => $column,
							'existing' => $this->get_columns(),
						)
					);
				}
			}
		}

		return ! $errors->has_errors() ? true : $errors;
	}
}
