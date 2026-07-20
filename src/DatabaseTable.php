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

use Exception;
use Throwable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Base exception for the CustomTableManager library.
 */
class CustomTableManagerException extends Exception {}

/**
 * Exception thrown for configuration-related errors (e.g., invalid config array).
 */
class TableConfigurationException extends CustomTableManagerException {}

/**
 * Exception thrown for errors during table operations (CREATE, DROP, UPDATE).
 */
class TableOperationException extends CustomTableManagerException {}

/**
 * Represents a database table configuration and provides methods
 * for creation, deletion, and updates.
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
		'create', // Can be false or SQL string.
		'updates', // Now expects array<string|array<string>>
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

		if ( ! isset( $config['name'] ) || ! is_string( $config['name'] ) || empty( $config['name'] ) ) {
			$error_msg = 'DatabaseTable config requires a non-empty string "name".';
			$this->logger->error( $error_msg, array( 'config' => $config ) );
			throw new TableConfigurationException( $error_msg );
		}
		if ( ! isset( $config['columns'] ) || ! is_array( $config['columns'] ) ) {
			$error_msg = 'DatabaseTable config requires an array "columns".';
			$this->logger->error(
				$error_msg,
				array(
					'table'  => $config['name'] ?? 'UNKNOWN',
					'config' => $config,
				)
			);
			throw new TableConfigurationException( $error_msg );
		}

		if ( isset( $config['create'] ) ) {
			if ( false === $config['create'] ) {
				$this->allow_create        = false;
				$this->create_sql_template = '';
			} elseif ( is_string( $config['create'] ) && ! empty( $config['create'] ) ) {
				$this->allow_create        = true;
				$this->create_sql_template = $config['create'];
			} else {
				$error_msg = 'DatabaseTable config key "create" must be false or a non-empty SQL string. Found: ' . gettype( $config['create'] );
				$this->logger->error(
					$error_msg,
					array(
						'table'  => $config['name'] ?? 'UNKNOWN',
						'config' => $config,
					)
				);
				throw new TableConfigurationException( $error_msg );
			}
		} else {
			$error_msg = 'DatabaseTable config requires the "create" key (either false or a non-empty SQL string).';
			$this->logger->error(
				$error_msg,
				array(
					'table'  => $config['name'] ?? 'UNKNOWN',
					'config' => $config,
				)
			);
			throw new TableConfigurationException( $error_msg );
		}

		foreach ( array_keys( $config ) as $key ) {
			if ( ! in_array( $key, self::$default_keys, true ) ) {
				$defaults  = implode( ', ', self::$default_keys );
				$error_msg = "Unexpected key '$key' found in table config for '{$config['name']}'. Allowed keys: $defaults.";
				$this->logger->error( $error_msg, array( 'table' => $config['name'] ?? 'UNKNOWN' ) );
				throw new TableConfigurationException( $error_msg );
			}
		}

		$this->name    = $config['name'];
		$this->columns = $config['columns'];

		if ( isset( $config['updates'] ) ) {
			if ( ! is_array( $config['updates'] ) ) {
				$error_msg = 'DatabaseTable config key "updates" must be an array. Found: ' . gettype( $config['updates'] );
				$this->logger->error( $error_msg, array( 'table' => $config['name'] ?? 'UNKNOWN' ) );
				throw new TableConfigurationException( $error_msg );
			}
			foreach ( $config['updates'] as $version => $update ) {
				if ( ! self::is_valid_update( $update ) ) {
					$error_msg = "Update for version '$version' must be 'create', a non-empty SQL string, or an array of such strings.";
					$this->logger->warning(
						$error_msg,
						array(
							'table'   => $config['name'] ?? 'UNKNOWN',
							'version' => $version,
						)
					);
				}
			}
			$this->updates = $config['updates'];
		} else {
			$this->updates = array();
		}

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

		if ( empty( $this->create_sql_template ) || ! is_string( $this->create_sql_template ) ) {
			$error_msg = "Invalid or empty 'create' SQL template provided for table '{$this->name}'.";
			$this->logger->error( $error_msg, array( 'table' => $this->name ) );
			throw new TableOperationException( $error_msg );
		}
		if ( empty( $this->columns ) || ! is_array( $this->columns ) ) {
			$error_msg = "Cannot build CREATE SQL for table '{$this->name}' without column definitions.";
			$this->logger->error( $error_msg, array( 'table' => $this->name ) );
			throw new TableOperationException( $error_msg );
		}

		$this->logger->debug( 'Building CREATE SQL.', array( 'table' => $this->name ) );

		$sql_template = preg_replace( '/\/\*.*?\*\//s', '', $this->create_sql_template );
		$sql_template = trim( preg_replace( '/--.*$/m', '', $sql_template ) );

		$columns_create_sql = '';
		foreach ( $this->columns as $name => $definition ) {
			if ( empty( $definition ) || ! is_string( $definition ) ) {
				$error_msg = "Invalid definition for column '$name' in table '{$this->name}'.";
				$this->logger->error(
					$error_msg,
					array(
						'table'  => $this->name,
						'column' => $name,
					)
				);
				throw new TableOperationException( $error_msg );
			}
			$columns_create_sql .= "\t" . '`' . $this->wpdb->_escape( $name ) . '` ' . $definition . ",\n";
		}
		$columns_create_sql = rtrim( trim( $columns_create_sql ), ',' );

		if ( empty( $columns_create_sql ) ) {
			$error_msg = "No valid column definitions found to build CREATE SQL for table '{$this->name}'.";
			$this->logger->error( $error_msg, array( 'table' => $this->name ) );
			throw new TableOperationException( $error_msg );
		}

		$replacements = array(
			'{name}'           => '`' . $this->wpdb->_escape( $this->name ) . '`',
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
	 * @global \wpdb $this->wpdb WordPress database abstraction object.
	 *
	 * @return void
	 * @throws TableOperationException If checking table existence fails, building SQL fails, or the CREATE query fails.
	 */
	public function create_table(): void {

		$context = array( 'table' => $this->name );
		$this->logger->info( 'Attempting to create table.', $context );

		if ( ! $this->allow_create ) {
			$message = 'Table creation skipped based on configuration (\'create\' => false).';
			$this->logger->info( $message, $context );
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- False positive with SHOW TABLES LIKE. It is prepared.
		$table_exists = $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->name ) );

		if ( $this->name === $table_exists ) {
			$message = 'Table already exists.';
			$this->logger->info( $message, $context );
			return;
		} elseif ( null === $table_exists && $this->wpdb->last_error ) {
			$error_msg = "Error checking if table '{$this->name}' exists: {$this->wpdb->last_error}";
			$this->logger->error( $error_msg, $context );
			throw new TableOperationException( $error_msg );
		}

		$sql = $this->build_create_sql();

		$this->wpdb->suppress_errors( true );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- CREATE TABLE cannot be prepared.
		$result = $this->wpdb->query( $sql );
		$this->wpdb->suppress_errors( false );

		if ( false === $result ) {
			$error_msg = "Failed to execute CREATE statement for table '{$this->name}'. Error: {$this->wpdb->last_error}";
			$this->logger->error( $error_msg, array_merge( $context, array( 'sql' => $sql ) ) );
			throw new TableOperationException( $error_msg );
		} else {
			$message = "Table '{$this->name}' created successfully.";
			$this->logger->info( $message, $context );
		}
	}

	/**
	 * Drops the database table if it exists.
	 *
	 * @global \wpdb $this->wpdb WordPress database abstraction object.
	 *
	 * @return void
	 * @throws TableOperationException If the DROP query fails.
	 */
	public function drop_table(): void {

		$context = array( 'table' => $this->name );
		$this->logger->info( 'Attempting to drop table.', $context );

		if ( empty( $this->create_sql_template ) ) {
			$message = "Skipping drop for table '{$this->name}': Table lacks a 'create' definition in config.";
			$this->logger->warning( $message, $context );
			return;
		}

		$sql = 'DROP TABLE IF EXISTS `' . $this->wpdb->_escape( $this->name ) . '`;';

		$this->wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DROP TABLE cannot be prepared.
		$result = $this->wpdb->query( $sql );
		$this->wpdb->suppress_errors( false );
		if ( false === $result ) {
			$error_msg = "Failed to execute DROP statement for table '{$this->name}'. Error: {$this->wpdb->last_error}";
			$this->logger->error( $error_msg, array_merge( $context, array( 'sql' => $sql ) ) );
			throw new TableOperationException( $error_msg );
		} else {
			$message = "Table '{$this->name}' dropped successfully (or did not exist).";
			$this->logger->info( $message, $context );
		}
	}

	/**
	 * Get relevant update version numbers based on the old version.
	 * If a version was skipped, necessary updates are returned in the correct order.
	 *
	 * @param string $old_version The currently installed version string.
	 * @param string $new_version The target version string (currently unused in logic but good for context).
	 * @return string[] An array of version number strings that need updates applied, sorted chronologically.
	 */
	public function get_table_updates( string $old_version, string $new_version ): array {
		$updates_due = array();

		foreach ( $this->updates as $update_version => $update_sql ) {
			if ( version_compare( $old_version, $update_version, '<' ) ) {
				$updates_due[] = $update_version;
			}
		}
		usort( $updates_due, 'version_compare' );
		return $updates_due;
	}

	/**
	 * Executes table updates for the specified version numbers.
	 * Retrieves necessary update definitions via `get_table_updates`.
	 * Handles potential errors during the update process by throwing exceptions.
	 *
	 * @param string[] $version_numbers Array of version strings for which to apply updates.
	 * @return void
	 * @throws TableOperationException If the WordPress environment is not loaded, or if any update step (create or query execution) fails.
	 */
	public function execute_table_updates( array $version_numbers ): void {
		if ( ! defined( '\ABSPATH' ) ) {
			$error_msg = 'WordPress environment not loaded (ABSPATH missing). Cannot include upgrade.php.';
			$this->logger->critical( $error_msg, array( 'table' => $this->name ) );
			throw new TableOperationException( $error_msg );
		}
		require_once \ABSPATH . 'wp-admin/includes/upgrade.php';

		$context = array( 'table' => $this->name );

		foreach ( $version_numbers as $version_number ) {
			$version_context = array_merge( $context, array( 'update_version' => $version_number ) );
			$this->logger->info( "Applying update for table '{$this->name}', version '{$version_number}'.", $version_context );

			if ( ! isset( $this->updates[ $version_number ] ) ) {
				$this->logger->warning( "Update definition missing for table '{$this->name}', version '{$version_number}'. Skipping.", $version_context );
				continue;
			}

			$sql_updates = $this->updates[ $version_number ];

			if ( ! is_array( $sql_updates ) ) {
				$sql_updates = array( $sql_updates );
			}

			$this->logger->debug( 'SQL/Actions for version update.', array_merge( $version_context, array( 'actions' => $sql_updates ) ) );

			if ( in_array( 'create', $sql_updates, true ) ) {
				$this->logger->info( "Executing 'create' action for table '{$this->name}', version '{$version_number}'.", $version_context );
				try {
					$this->create_table();
					$this->logger->info( "'Create' action completed for version '{$version_number}'.", $version_context );
				} catch ( TableOperationException $e ) {
					$error_msg = "Failed 'create' action during update to version '{$version_number}' for table '{$this->name}': " . $e->getMessage();
					$this->logger->error( $error_msg, $version_context );
					throw new TableOperationException( $error_msg, 0, $e );
				}
				continue;
			}

			foreach ( $sql_updates as $index => $sql_template ) {
				if ( 'create' === $sql_template ) {
					continue;
				}

				$replacements = array(
					'{name}' => '`' . $this->wpdb->_escape( $this->name ) . '`',
				);
				$sql          = str_ireplace( array_keys( $replacements ), array_values( $replacements ), $sql_template );

				if ( ! is_string( $sql ) || empty( $sql ) ) {
					$this->logger->warning( "Invalid SQL statement or action at index $index for version '{$version_number}'. Skipping.", $version_context );
					continue;
				}

				$query_context = array_merge(
					$version_context,
					array(
						'sql_index'   => $index,
						'sql_preview' => substr(
							$sql,
							0,
							100
						) . '...',
					)
				);
				$this->logger->debug( 'Executing update query.', $query_context );

				try {
					$this->wpdb->suppress_errors( true );
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Update SQL is dynamic and provided by config.
					$result = $this->wpdb->query( $sql );
					// Read the driver errno straight after the query: any later call may run its own
					// query and clobber it.
					$errno = $this->last_errno();
					$this->wpdb->suppress_errors( false );

					if ( false === $result ) {
						$last_error = $this->wpdb->last_error ? $this->wpdb->last_error : 'Unknown query error.';

						$benign = $this->benign_update_error( $errno, $last_error );
						if ( null !== $benign ) {
							// Already applied by an earlier (partial or concurrent) run. Not a failure:
							// the schema is in the state this statement wanted, so keep going.
							$this->logger->info(
								"Skipping already-applied update query for table '{$this->name}', version '{$version_number}': {$benign}.",
								$query_context
							);
							continue;
						}

						$error_msg = "Error executing update query for table '{$this->name}', version '{$version_number}': {$last_error}";
						$this->logger->error( $error_msg, $query_context );
						throw new TableOperationException( $error_msg );
					} else {
						$this->logger->debug( 'Update query executed successfully.', $query_context );
					}
				} catch ( Throwable $e ) {
					$this->wpdb->suppress_errors( false );
					$error_message = $e->getMessage();
					$this->logger->error( "Exception executing update query for table '{$this->name}', version '{$version_number}': {$error_message}", $query_context );
					throw new TableOperationException( "Exception executing update query for version '{$version_number}': {$error_message}", 0, $e );
				}
			}

			$this->logger->info( "Successfully applied update for table '{$this->name}', version '{$version_number}'.", $version_context );

		}

		$this->logger->info( "All table updates applied successfully for '{$this->name}'.", $context );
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
