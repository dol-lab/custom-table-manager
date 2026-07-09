<?php
/**
 * Database Manager Class
 *
 * Manages multiple DatabaseTable objects for installation, updates, and deletion.
 *
 * @package DolLab\CustomTableManager
 */

declare(strict_types=1);

namespace DolLab\CustomTableManager;

use Exception;
use Psr\Log\LoggerInterface;
use DolLab\CustomTableManager\DatabaseTable;
use DolLab\CustomTableManager\LoggerErrorLog;
use DolLab\CustomTableManager\TableConfigurationException;
use DolLab\CustomTableManager\TableOperationException;

/**
 * Orchestrates database operations (install, update, uninstall) across multiple tables.
 */
class SchemaManager {

	/**
	 * Holds DatabaseTable objects, keyed by table name.
	 *
	 * @var DatabaseTable[]
	 */
	private array $tables = array();

	/**
	 * Logger instance.
	 *
	 * @var LoggerInterface
	 */
	private LoggerInterface $logger;

	/**
	 * Constructor.
	 * Initializes the manager with table configurations and a logger.
	 *
	 * @param array<int, array<string, mixed>> $table_configs An array of table configuration arrays.
	 * @param \wpdb                            $wpdb          WordPress database abstraction object.
	 * @param LoggerInterface|null             $logger        Optional PSR-3 logger instance. Defaults to NullLogger.
	 * @throws TableConfigurationException If any table configuration is invalid during DatabaseTable instantiation.
	 * @throws Exception If a non-configuration related error occurs during initialization.
	 */
	public function __construct( array $table_configs, \wpdb $wpdb, ?LoggerInterface $logger = null ) {
		// Injected loggers receive raw PSR-3 records (message + context) untouched; per PSR-3,
		// interpolation is the logger's job (wrap yours in InterpolatingLogger to opt in). Only
		// the internal default is wrapped, so plain error_log output stays self-contained.
		$this->logger = $logger ?? InterpolatingLogger::wrap( new LoggerErrorLog() );
		$this->logger->info( 'Initializing Database Manager.', array( 'table_count' => count( $table_configs ) ) );

		foreach ( $table_configs as $index => $config ) {
			if ( ! is_array( $config ) ) {
				$error_msg = "Invalid table configuration at index $index - expected array, got " . gettype( $config ) . '.';
				$this->logger->error( $error_msg );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableConfigurationException( $error_msg ); // Use specific exception.
			}
			try {
				$table_object = new DatabaseTable( $config, $wpdb, $this->logger );
				$table_name   = $table_object->name;
				if ( isset( $this->tables[ $table_name ] ) ) {
					// Handle duplicate table names in config if necessary.
					$this->logger->warning( "Duplicate table name configuration found: '$table_name'. Overwriting previous definition.", array( 'table' => $table_name ) );
				}
				$this->tables[ $table_name ] = $table_object;
				$this->logger->debug( 'Loaded configuration for table.', array( 'table' => $table_name ) );
			} catch ( TableConfigurationException $e ) {
				$error_msg = "Configuration error for table at index $index ('" . ( $config['name'] ?? 'UNKNOWN' ) . "'): " . $e->getMessage();
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableConfigurationException( $error_msg, 0, $e );
			} catch ( Exception $e ) {
				// Catch any other unexpected exceptions during DatabaseTable instantiation.
				$error_msg = "Unexpected error initializing table at index $index ('" . ( $config['name'] ?? 'UNKNOWN' ) . "'): " . $e->getMessage();
				$this->logger->error( $error_msg, array( 'exception' => $e ) );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new Exception( $error_msg, 0, $e );
			}
		}
		$this->logger->debug( 'Database Manager initialized successfully.' );
	}

	/**
	 * Sets or replaces the logger instance used by the manager and all managed tables.
	 *
	 * The tables were constructed with the manager's initial logger, so they must be updated
	 * too — otherwise per-table records (create/drop/update details) keep going to the old one.
	 *
	 * @param LoggerInterface $logger The PSR-3 logger instance to use.
	 * @return void
	 */
	public function add_logger( LoggerInterface $logger ): void {
		$this->logger = $logger;
		foreach ( $this->tables as $table_object ) {
			$table_object->set_logger( $logger );
		}
	}

	/**
	 * Installs all configured database tables.
	 * Halts and throws an exception if any table creation fails.
	 *
	 * @return void
	 * @throws TableOperationException If creating any table fails.
	 */
	public function install(): void {
		$this->logger->info( 'Starting installation process.' );

		if ( empty( $this->tables ) ) {
			$this->logger->warning( 'Installation skipped: No tables configured.' );
			return; // Nothing to install.
		}

		foreach ( $this->tables as $table_name => $table_object ) {
			$context = array( 'table' => $table_name );
			$this->logger->debug( 'Processing install for table.', $context );
			try {
				$table_object->create_table();
				// Log success for this table (create_table logs details).
				$this->logger->debug( 'Install check/creation completed for table.', $context );
			} catch ( TableOperationException $e ) {
				// Error is already logged by create_table.
				$error_msg = "Installation failed for table '{$table_name}': " . $e->getMessage();
				$this->logger->error( $error_msg, $context );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableOperationException( $error_msg, 0, $e );
			} catch ( Exception $e ) {
				// Catch any other unexpected exceptions.
				$error_msg = "Unexpected error during installation of table '{$table_name}': " . $e->getMessage();
				$this->logger->error( $error_msg, array_merge( $context, array( 'exception' => $e ) ) );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableOperationException( $error_msg, 0, $e ); // Wrap in TableOperationException.
			}
		}

		// If loop completes without exceptions, installation was successful.
		$this->logger->info( 'Installation process completed successfully for all tables.' );
		// Void return indicates success.
	}

	/**
	 * Uninstalls (drops) all configured database tables.
	 * Halts and throws an exception if any table drop fails.
	 * Iterates in reverse order to potentially handle foreign key dependencies better.
	 *
	 * @return void
	 * @throws TableOperationException If dropping any table fails.
	 */
	public function uninstall(): void {
		$this->logger->info( 'Starting uninstallation process.' );

		if ( empty( $this->tables ) ) {
			$this->logger->warning( 'Uninstallation skipped: No tables configured.' );
			return; // Nothing to uninstall.
		}

		// Iterate in reverse to handle potential foreign key dependencies more gracefully.
		foreach ( array_reverse( $this->tables ) as $table_name => $table_object ) {
			$context = array( 'table' => $table_name );
			$this->logger->debug( 'Processing uninstall for table.', $context );
			try {
				// drop_table() now returns void and throws TableOperationException on failure.
				$table_object->drop_table();
				// Log success for this table (drop_table logs details).
				$this->logger->debug( 'Uninstall completed for table.', $context );
			} catch ( TableOperationException $e ) {
				// Error is already logged by drop_table.
				$error_msg = "Uninstallation failed for table '{$table_name}': " . $e->getMessage();
				$this->logger->error( $error_msg, $context );
				// Re-throw the exception to halt the uninstallation process.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableOperationException( $error_msg, 0, $e );
			} catch ( Exception $e ) {
				// Catch any other unexpected exceptions.
				$error_msg = "Unexpected error during uninstallation of table '{$table_name}': " . $e->getMessage();
				$this->logger->error( $error_msg, array_merge( $context, array( 'exception' => $e ) ) );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableOperationException( $error_msg, 0, $e ); // Wrap in TableOperationException.
			}
		}

		// If loop completes without exceptions, uninstallation was successful.
		$this->logger->info( 'Uninstallation process completed successfully for all tables.' );
		// Void return indicates success.
	}

	/**
	 * Updates all configured database tables based on version changes.
	 * Uses `DatabaseTable::get_table_updates` and `DatabaseTable::execute_table_updates`.
	 * Halts and throws an exception if any table update fails.
	 *
	 * @param string $old_version The previously installed version string (e.g., '1.0.0').
	 * @param string $new_version The target version string (e.g., '1.1.0'). Used for logging context.
	 * @return void
	 * @throws TableOperationException If any table update fails.
	 */
	public function update_table_version( string $old_version, string $new_version ): void {
		$context = array(
			'from_version' => $old_version,
			'to_version'   => $new_version,
		);
		$this->logger->info( 'Starting update process.', $context );

		if ( empty( $this->tables ) ) {
			$this->logger->warning( 'Update skipped: No tables configured.', $context );
			return; // Nothing to update.
		}

		if ( version_compare( $old_version, $new_version, '>=' ) ) {
			$this->logger->info( 'No update needed: Installed version is current or newer.', $context );
			return; // Already up-to-date.
		}

		foreach ( $this->tables as $table_name => $table_object ) {
			$table_context = array_merge( $context, array( 'table' => $table_name ) );
			$this->logger->debug( 'Checking updates for table.', $table_context );

			// Get the list of update versions needed for this table.
			$updates_due = $table_object->get_table_updates( $old_version, $new_version );

			if ( empty( $updates_due ) ) {
				$this->logger->debug( 'No applicable updates found for this table in the version range.', $table_context );
				continue; // Move to the next table.
			}

			$this->logger->info( 'Found updates to apply for table.', array_merge( $table_context, array( 'versions' => $updates_due ) ) );

			try {
				// Execute the updates for the identified versions.
				$table_object->execute_table_updates( $updates_due );
				$this->logger->info( 'Successfully applied updates for table.', $table_context );
			} catch ( TableOperationException $e ) {
				$error_msg = "Update failed for table '{$table_name}': " . $e->getMessage();
				$this->logger->error( $error_msg, $table_context );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableOperationException( $error_msg, 0, $e );
			} catch ( Exception $e ) {
				// Catch any other unexpected exceptions.
				$error_msg = "Unexpected error during update of table '{$table_name}': " . $e->getMessage();
				$this->logger->error( $error_msg, array_merge( $table_context, array( 'exception' => $e ) ) );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new TableOperationException( $error_msg, 0, $e ); // Wrap in TableOperationException.
			}
		}

		// If loop completes without exceptions, update was successful.
		$this->logger->info( 'Update process completed successfully for all tables.', $context );
	}

	/**
	 * Retrieves a specific DatabaseTable object by its name.
	 *
	 * @param string $table_name The name of the table to retrieve.
	 * @return DatabaseTable The DatabaseTable object.
	 * @throws TableConfigurationException If the table name is not found in the manager.
	 */
	public function get_table( string $table_name ): DatabaseTable {
		if ( ! isset( $this->tables[ $table_name ] ) ) {
			$error_msg = "Table object not found in manager for table name: '{$table_name}'.";
			$this->logger->error( $error_msg, array( 'table' => $table_name ) );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new TableConfigurationException( $error_msg );
		}
		return $this->tables[ $table_name ];
	}

	/**
	 * Retrieves all managed DatabaseTable objects.
	 *
	 * @return DatabaseTable[] An array of all DatabaseTable objects managed by this instance.
	 */
	public function get_all_tables(): array {
		return $this->tables;
	}

	/**
	 * Get the configured logger instance.
	 *
	 * @return LoggerInterface
	 */
	public function get_logger(): LoggerInterface {
		return $this->logger;
	}
}
