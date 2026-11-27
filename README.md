# WordPress Custom Table Manager

A PHP library that manages the lifecycle (installation, updates, deletion) of custom WordPress database tables via configuration, with PSR-3 logging. Schema management only (CREATE, ALTER, DROP) — no data manipulation.

## Motivation

A simple schema manager where all table configuration (including updates) is visible in a single file. The only dependencies are a PSR-3 logger and WordPress.

## Installation

```bash
composer require dol-lab/custom-table-manager
```

## Usage

### 1. Define table configurations

Return an array of table definitions (e.g. from `config/database-tables.php`). Use the full, prefixed table name (`$wpdb->prefix . '...'`). The library replaces `{name}` in the `create` template and in update SQL; `{columns_create}` (generated from `columns`) only in the `create` template.

```php
return array(
    array(
        'name'    => $wpdb->prefix . 'my_logs',
        'columns' => array(
            'log_id'      => 'bigint(20) unsigned NOT NULL AUTO_INCREMENT',
            'log_type'    => 'varchar(50) NOT NULL',
            'log_message' => 'text',
        ),
        'create'  => "CREATE TABLE {name} (
            {columns_create},
            PRIMARY KEY (log_id)
        )",
        'updates' => array(
            '1.1.0' => 'create', // Special keyword: table was introduced in this version.
            '1.2.0' => array(    // One SQL string, or a list of these (run in order, 'create' included).
                'ALTER TABLE {name} MODIFY COLUMN `log_message` LONGTEXT',
                'ALTER TABLE {name} ADD INDEX `log_type_idx` (`log_type`)',
            ),
        ),
    ),
    // ... more tables
);
```

**Keys:** `name` (string, required) — full prefixed table name · `columns` (array, required) — `['column' => 'SQL definition']` · `create` (string|false, required) — CREATE TABLE template, `false` disables creation · `updates` (array, optional) — `['version' => 'create'|SQL|list of these]`; any other value throws at construction.

### 2. Logging (optional)

Pass any PSR-3 logger as the third `SchemaManager` argument. Default: `LoggerErrorLog` (PHP `error_log()`, threshold ERROR); a directly constructed `DatabaseTable` defaults to `NullLogger`.

Injected loggers receive raw PSR-3 records: a message (which may contain `{placeholder}` tokens) plus a structured context array — interpolating is the logger's job. If your logger doesn't interpolate (or complains about unreferenced context keys), wrap it in the bundled decorator:

```php
use DolLab\CustomTableManager\InterpolatingLogger;

$manager = new SchemaManager( $configs, $wpdb, new InterpolatingLogger( $logger ) );
```

`InterpolatingLogger` interpolates `{placeholders}`, appends leftover context as `" | key=value"`, and delegates a self-contained message string. Two kinds of keys are passed through instead of folded in: `_`-prefixed keys (reserved meta, e.g. `_source`) and the PSR-3 `exception` key holding a `Throwable`. All other structured context does **not** reach the wrapped logger — don't opt in if you store or filter on context fields.

### 3. Integrate with your plugin

All operations throw on failure (`TableConfigurationException` during construction, `TableOperationException` during operations) — wrap them in `try...catch`. `SchemaManager` logs each failure once (level error) before it throws; `DatabaseTable` throws without logging, so log what you catch when you call it directly.

```php
use DolLab\CustomTableManager\SchemaManager;
use DolLab\CustomTableManager\UpdateLock;

// Activation:
register_activation_hook( __FILE__, function () use ( $logger ) {
    global $wpdb;
    try {
        $configs = require __DIR__ . '/config/database-tables.php';
        ( new SchemaManager( $configs, $wpdb, $logger ) )->install();
        update_site_option( 'myplugin_db_version', MYPLUGIN_VERSION );
    } catch ( \Exception $e ) {
        $logger->critical( 'Activation failed: ' . $e->getMessage() );
    }
} );

// Update check (e.g. on 'plugins_loaded'), one request at a time (see Notes):
UpdateLock::run_once( $wpdb, 'myplugin_db_version', MYPLUGIN_VERSION, function ( $installed ) use ( $configs, $wpdb, $logger ) {
    if ( false === $installed ) {
        return false; // Not installed yet: activation does that.
    }
    try {
        ( new SchemaManager( $configs, $wpdb, $logger ) )->update_table_version( $installed, MYPLUGIN_VERSION );
        return true; // Stores MYPLUGIN_VERSION.
    } catch ( \Exception $e ) {
        $logger->critical( 'DB update failed: ' . $e->getMessage() );
        return false;
    }
}, $logger );

// Uninstall hook: ( new SchemaManager( $configs, $wpdb, $logger ) )->uninstall();
```

### Manager methods

*   `install(): void` — creates missing tables.
*   `update_table_version(string $old, string $new): void` — applies due `updates`.
*   `uninstall(): void` — drops all configured tables.
*   `add_logger(LoggerInterface $logger): void` — replaces the logger on the manager **and all managed tables**.
*   `get_logger(): LoggerInterface` — the logger currently in use.
*   `get_table(string $name): DatabaseTable` / `get_all_tables(): DatabaseTable[]` — access managed table objects.

### Notes

*   Uses direct `CREATE TABLE`/`ALTER TABLE` queries, not WordPress's `dbDelta` — ensure your SQL fits your target MySQL/MariaDB version.
*   Run updates through `UpdateLock::run_once( $wpdb, $option, $new_version, $update, $logger )`. Every request compares the stored version at boot, so without it all requests that boot before the version is bumped run the update side by side (dozens on a deploy under traffic), and a second `ALTER` of a rename fails. It takes a MySQL `GET_LOCK` (freed when a request dies), reads the version again past the option cache, calls `$update( string|false $installed )` only if it is still behind, and stores `$new_version` when `$update` returns true. A request that waits over `UpdateLock::WAIT` (30 s) answers 503 with `Retry-After` instead of running new code against a schema still being updated.
*   The version lives in a site option: network-wide on multisite, a regular option on single-site.
*   An update runs when its version is above the installed one and at most the version being installed. One keyed above `MYPLUGIN_VERSION` waits until the version reaches it.
